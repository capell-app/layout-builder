<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Support\PageDrafts\PageFormDraftPart;
use Capell\BlockLibrary\Actions\ResolveBuilderBlockMediaAction;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\Enums\LayoutEnum;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Models\ContentLock;
use Capell\Core\Models\Language;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Creator\LayoutCreator;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Support\CapellLayoutManager;
use Capell\LayoutBuilder\Support\Creator\WidgetCreator;
use Capell\LayoutBuilder\Support\EditorDraft\EditorDraftPart;
use Capell\LayoutBuilder\Support\EditorDraft\PageFormChanges;
use Capell\LayoutBuilder\Tests\Fixtures\PersonOnSite;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    test()->actingAsAdmin();
    config()->set('capell-layout-builder.editor_mode.default', 'layout_first');
});

afterEach(function (): void {
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->teams = false;
    config(['permission.teams' => false]);
});

/** @return array{Page, Translation} a live page that shows its own text */
function pageWithText(): array
{
    $language = Language::factory()->english()->create();
    $site = Site::factory()->language($language)->withTranslations([$language], siteDomainData: ['domain' => 'localhost', 'path' => null])->create();
    resolve(WidgetCreator::class)->pageContentWidget();
    $layout = resolve(LayoutCreator::class)->create(LayoutEnum::Default);
    $layout->forceFill(['name' => 'Legal', 'site_id' => $site->getKey(), 'default' => false, 'containers' => ['main' => ['widgets' => [['widget_key' => 'page-content', 'occurrence' => 1]]]]])->save();
    $page = Page::factory()->site($site)->layout($layout)->withTranslations(
        [$language],
        data: ['title' => 'Terms', 'content' => '<p>Plain-language summary</p>', 'meta' => ['description' => 'What we agree', 'label' => 'Terms menu']],
        slug: 'terms',
    )->create(['name' => 'Terms', 'visible_from' => now()->subDay(), 'visible_until' => null])->refresh();

    return [$page, $page->translations()->sole()];
}

function pageTextEditor(Page $page, bool $fullScreen = true): Testable
{
    app()->forgetScopedInstances();
    CapellLayoutManager::clearContainerWidgets();

    return Livewire::test(LayoutBuilder::class, [
        'siteId' => $page->site_id, 'layoutId' => $page->layout_id, 'pageId' => $page->getKey(), 'pageClass' => Page::class, 'fullScreen' => $fullScreen,
    ]);
}

/** @param  array<string, mixed>  $words by their path in the translation */
function typePageText(Testable $editor, Translation $translation, array $words): Testable
{
    $editor->mountAction('editPageText')->assertActionMounted('editPageText');

    foreach ($words as $path => $value) {
        $editor->set('mountedActions.0.data.translations.record-' . $translation->id . '.' . $path, $value);
    }

    return $editor->callMountedAction();
}

it('changes the text of the page in its draft, and puts it live with Publish', function (): void {
    // Bug caught: a click on the page's text led to a panel that said "Words: None", with nowhere to change it.
    [$page, $live] = pageWithText();

    typePageText(pageTextEditor($page), $live, ['content' => '<p>In plain words</p>', 'meta.description' => 'What you can expect'])->assertHasNoErrors();

    expect($live->refresh()->content)->toContain('Plain-language summary')
        ->and(data_get(PageDraft::of($page)?->part(EditorDraftPart::KEY), 'headline.' . $live->id))->toHaveKeys(['content', 'meta.description']);

    // Whoever opens it again finds the draft's text.
    $again = pageTextEditor($page)->mountAction('editPageText');
    expect(json_encode($again->get('mountedActions.0.data.translations')))->toContain('In plain words');

    pageTextEditor($page)->callAction('publishPage')->assertHasNoErrors();

    expect($live->refresh()->content)->toContain('In plain words')
        ->and($live->title)->toBe('Terms')
        ->and($live->meta)->toMatchArray(['description' => 'What you can expect', 'label' => 'Terms menu'])
        ->and(PageDraft::of($page))->toBeNull();
});

it('says at once that the saved text waits, and offers to publish it', function (): void {
    [$page, $live] = pageWithText();
    $editor = pageTextEditor($page)->assertDontSee(__('capell-admin::page_saving.waiting'));

    typePageText($editor, $live, ['content' => '<p>In plain words</p>'])
        ->assertHasNoErrors()
        ->assertSee(__('capell-admin::page_saving.waiting'));
});

it('starts from the words that wait in the page form, and does not ask about them again', function (): void {
    // Bug caught: the window showed the older live text, and saving it threw away what was typed in the page form.
    [$page, $live] = pageWithText();
    $row = 'record-' . $live->id;
    Livewire::test(EditPage::class, ['record' => $page->getKey()])
        ->set('data.translations.' . $row . '.title', 'Our terms')->set('data.translations.' . $row . '.content', '<p>Typed in the form</p>')->callAction('saveDraft');
    ContentLock::query()->delete();

    $editor = pageTextEditor($page)->mountAction('editPageText')
        ->assertSet('mountedActions.0.data.translations.' . $row . '.title', 'Our terms');
    expect(json_encode($editor->get('mountedActions.0.data.translations')))->toContain('Typed in the form');

    $editor->set('mountedActions.0.data.translations.' . $row . '.content', '<p>Typed here since</p>')->callMountedAction()->assertHasNoErrors();
    $draft = PageDraft::of($page);
    $form = $draft?->part(PageFormDraftPart::KEY);

    expect(json_encode(data_get($form, 'translations.' . $row . '.content')))->toContain('Typed here since')
        ->and($draft instanceof PageDraft ? PageFormChanges::in($draft, $page) : null)->toBe([]);

    ContentLock::query()->delete();
    pageTextEditor($page)->callAction('publishPage')->assertHasNoErrors()->assertActionNotMounted('answerSaveQuestion');

    expect($live->refresh()->content)->toContain('Typed here since')->and($live->title)->toBe('Our terms')
        ->and($live->meta)->toMatchArray(['description' => 'What we agree', 'label' => 'Terms menu']);
});

it('saves nothing over a text that somebody changed since the window was opened', function (): void {
    [$page, $live] = pageWithText();
    $editor = pageTextEditor($page)->mountAction('editPageText');
    $live->update(['content' => '<p>Changed by a colleague</p>']);

    $editor->set('mountedActions.0.data.translations.record-' . $live->id . '.content', '<p>Mine</p>')->callMountedAction()
        ->assertActionMounted('editPageText')->assertNotified(__('capell-layout-builder::message.page_text_changed'));

    expect($live->refresh()->content)->toContain('Changed by a colleague')->and(PageDraft::of($page))->toBeNull();
});

it('says why somebody without the right to edit the page cannot change its text, and writes nothing', function (): void {
    [$page, $live] = pageWithText();
    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    PersonOnSite::signIn(test()->createUser(), Site::query()->findOrFail($page->site_id), RoleTemplate::Author, [['view', 'Layout'], ['update', 'Layout'], ['view', 'Widget']]);
    Gate::before(static fn (mixed $user, string $ability, array $arguments): ?bool => $ability === 'update' && ($arguments[0] ?? null) instanceof Page ? false : null);

    $editor = pageTextEditor($page)->instance();
    assert($editor instanceof LayoutBuilder);

    expect($editor->pageText()->refusal())->toBe(__('capell-layout-builder::message.page_text_not_yours'))
        ->and(static fn (): bool => $editor->pageTextMayBeSaved())->toThrow(AuthorizationException::class)
        ->and($live->refresh()->title)->toBe('Terms');
});

it('leaves the text to the page form where the builder stands in it', function (): void {
    [$page] = pageWithText();

    pageTextEditor($page, fullScreen: false)->assertActionHidden('editPageText');
});

/** @param  array<string, mixed>  $words by their path in the translation, saved with Save draft on the page form */
function draftInPageForm(Page $page, Translation $translation, array $words): void
{
    ContentLock::query()->delete();
    app()->forgetScopedInstances();
    $form = Livewire::test(EditPage::class, ['record' => $page->getKey()]);

    foreach ($words as $path => $value) {
        $form->set('data.translations.record-' . $translation->id . '.' . $path, $value);
    }

    $form->callAction('saveDraft');
    ContentLock::query()->delete();
}

it('keeps text saved here when the page form then saves another field in the draft', function (): void {
    // Bug caught: the form's untouched fields hold the older live text. They counted as waiting, and the next save here put them back.
    [$page, $live] = pageWithText();
    typePageText(pageTextEditor($page), $live, ['title' => 'Editor title', 'content' => '<p>Editor text</p>'])->assertHasNoErrors();
    draftInPageForm($page, $live, ['meta.summary' => 'Summary from the form']);

    $editor = pageTextEditor($page)->mountAction('editPageText')
        ->assertSet('mountedActions.0.data.translations.record-' . $live->id . '.title', 'Editor title')
        ->assertSet('mountedActions.0.data.translations.record-' . $live->id . '.meta.summary', 'Summary from the form');
    $editor->set('mountedActions.0.data.translations.record-' . $live->id . '.meta.description', 'New description')->callMountedAction()->assertHasNoErrors();
    ContentLock::query()->delete();
    pageTextEditor($page)->callAction('publishPage')->assertActionNotMounted('answerSaveQuestion');

    expect($live->refresh()->title)->toBe('Editor title')->and($live->content)->toContain('Editor text')
        ->and($live->meta)->toMatchArray(['summary' => 'Summary from the form', 'description' => 'New description']);
});

it('puts words that are set back to the live ones back in the page form too', function (): void {
    // Bug caught: text that equals the live text is no change, so the form's draft kept its own words and Publish put those live.
    [$page, $live] = pageWithText();
    draftInPageForm($page, $live, ['title' => 'Our terms']);

    typePageText(pageTextEditor($page), $live, ['title' => 'Terms'])->assertHasNoErrors();
    expect(data_get(PageDraft::of($page)?->part(PageFormDraftPart::KEY), 'translations.record-' . $live->id . '.title'))->toBe('Terms');

    ContentLock::query()->delete();
    pageTextEditor($page)->callAction('publishPage');
    expect($live->refresh()->title)->toBe('Terms');
});

it('puts the live words live when they were put back in the page form after a save here', function (): void {
    // Bug caught: the form showed "Terms", and Publish put the older words of the editor live.
    [$page, $live] = pageWithText();
    draftInPageForm($page, $live, ['title' => 'Form title']);
    typePageText(pageTextEditor($page), $live, ['title' => 'Editor title'])->assertHasNoErrors();
    pageTextEditor($page)->call('duplicateWidget', 'main', 0);
    draftInPageForm($page, $live, ['title' => 'Terms']);

    ContentLock::query()->delete();
    app()->forgetScopedInstances();
    Livewire::test(EditPage::class, ['record' => $page->getKey()])
        ->assertSet('data.translations.record-' . $live->id . '.title', 'Terms')
        ->callAction('save')->assertHasNoErrors();

    expect($live->refresh()->title)->toBe('Terms');
});

it('puts the live words live when they are put back in the page form and saved straight away', function (): void {
    // Bug caught: only the stored draft was asked, and that still had the editor's words.
    [$page, $live] = pageWithText();
    draftInPageForm($page, $live, ['title' => 'Form title']);
    typePageText(pageTextEditor($page), $live, ['title' => 'Editor title', 'meta.summary' => 'Editor summary'])->assertHasNoErrors();

    ContentLock::query()->delete();
    app()->forgetScopedInstances();
    Livewire::test(EditPage::class, ['record' => $page->getKey()])
        ->assertSet('data.translations.record-' . $live->id . '.title', 'Editor title')
        ->set('data.translations.record-' . $live->id . '.title', 'Terms')
        ->callAction('save')->assertHasNoErrors();

    expect($live->refresh()->title)->toBe('Terms')->and($live->meta)->toMatchArray(['summary' => 'Editor summary']);
});

it('opens on the words that were put back in the page form, and does not bring the older ones back', function (): void {
    // Bug caught: the window showed the editor's older title, and saving another field put it in the page form again.
    [$page, $live] = pageWithText();
    draftInPageForm($page, $live, ['title' => 'Form title']);
    typePageText(pageTextEditor($page), $live, ['title' => 'Editor title'])->assertHasNoErrors();
    draftInPageForm($page, $live, ['title' => 'Terms']);

    $title = 'mountedActions.0.data.translations.record-' . $live->id . '.title';
    pageTextEditor($page)->mountAction('editPageText')->assertSet($title, 'Terms');
    typePageText(pageTextEditor($page), $live, ['meta.description' => 'New description'])->assertHasNoErrors();
    ContentLock::query()->delete();
    pageTextEditor($page)->callAction('publishPage')->assertHasNoErrors();

    expect($live->refresh()->title)->toBe('Terms')->and($live->meta)->toMatchArray(['description' => 'New description']);
});

it('leaves newer words of the page form alone when something else is saved in the editor', function (): void {
    // Bug caught: every save in the editor wrote the text it had saved before over what was typed in the form since.
    [$page, $live] = pageWithText();
    typePageText(pageTextEditor($page), $live, ['title' => 'Editor title'])->assertHasNoErrors();
    draftInPageForm($page, $live, ['title' => 'Form title']);

    pageTextEditor($page)->call('duplicateWidget', 'main', 0);
    expect(data_get(PageDraft::of($page)?->part(PageFormDraftPart::KEY), 'translations.record-' . $live->id . '.title'))->toBe('Form title');

    pageTextEditor($page)->mountAction('editPageText')
        ->assertSet('mountedActions.0.data.translations.record-' . $live->id . '.title', 'Form title')
        ->assertNotified(__('capell-layout-builder::message.page_text_newer_in_form'));
});

it('publishes in the same tab after a save here changed the draft of the page form', function (): void {
    // Bug caught: the person's own save counted as a colleague's unseen words, and Publish was refused until they reloaded.
    [$page, $live] = pageWithText();
    draftInPageForm($page, $live, ['title' => 'Our terms']);

    $editor = typePageText(pageTextEditor($page), $live, ['title' => 'Terms and conditions'])->assertHasNoErrors();
    $editor->callAction('publishPage');

    expect($live->refresh()->title)->toBe('Terms and conditions')->and(PageDraft::of($page))->toBeNull();
});

it('still refuses to publish what a colleague put in the page form since', function (): void {
    [$page, $live] = pageWithText();
    draftInPageForm($page, $live, ['title' => 'Our terms']);
    $editor = pageTextEditor($page);
    $draft = PageDraft::of($page);
    assert($draft instanceof PageDraft);
    $parts = $draft->parts;
    data_set($parts, 'form.translations.record-' . $live->id . '.title', 'From a colleague');
    $draft->forceFill(['parts' => $parts])->save();

    typePageText($editor, $live, ['meta.summary' => 'Mine']);
    $editor->callAction('publishPage');

    expect($live->refresh()->title)->toBe('Terms');
});

it('asks before blocks that a colleague changed are replaced', function (): void {
    // Bug caught: the words of a block were not compared, so any two lists of blocks counted as the same.
    [$page, $live] = pageWithText();
    $page->forceFill(['content_structure_override' => ContentStructure::Blocks->value])->save();
    $block = static fn (string $words): array => [['type' => 'content', 'data' => ['title' => $words]]];
    $live->update(['content' => $block('Live block')]);

    typePageText(pageTextEditor($page->refresh()), $live, ['content' => [(string) Str::uuid() => $block('Editor block')[0]]])->assertHasNoErrors();
    $live->refresh()->update(['content' => $block('Colleague block')]);
    ContentLock::query()->delete();
    pageTextEditor($page)->callAction('publishPage')->assertActionMounted('answerSaveQuestion');

    expect(json_encode($live->refresh()->content))->toContain('Colleague block');
});

it('keeps a picture uploaded in a block with the draft, and puts it live with the text', function (): void {
    // Bug caught: the save said it worked, and the picture was on neither the draft nor the page.
    Storage::fake('public');
    config(['filesystems.disks.public.visibility' => 'public']);
    [$page, $live] = pageWithText();
    $page->forceFill(['content_structure_override' => ContentStructure::Blocks->value])->save();
    $key = (string) Str::uuid();
    $live->update(['content' => [['type' => 'logos', 'data' => ['title' => 'Partners', 'media_key' => $key, 'logos' => []]]]]);

    $editor = pageTextEditor($page->refresh())->mountAction('editPageText');
    $content = 'mountedActions.0.data.translations.record-' . $live->id . '.content';
    $blocks = $editor->get($content);
    assert(is_array($blocks));
    $editor->set($content . '.' . array_key_first($blocks) . '.data.block_images.' . Str::uuid(), UploadedFile::fake()->image('partner.png', 40, 40))
        ->callMountedAction()->assertHasNoErrors();

    $draft = PageDraft::of($page);
    $picture = Media::query()->where('model_type', $draft?->getMorphClass())->where('model_id', $draft?->id)->sole();
    expect($picture->collection_name)->toBe(ResolveBuilderBlockMediaAction::collection($key));

    ContentLock::query()->delete();
    pageTextEditor($page)->callAction('publishPage')->assertHasNoErrors();

    $published = $live->refresh()->mediaOwner()->getMedia((string) ResolveBuilderBlockMediaAction::collection($key));
    expect($published->pluck('id')->all())->toBe([$picture->id])
        ->and(Storage::disk('public')->exists($picture->refresh()->getPathRelativeToRoot()))->toBeTrue();
});

it('shows a saved summary on a translation that had no settings yet', function (): void {
    [$page, $live] = pageWithText();
    DB::table('translations')->where('id', $live->id)->update(['meta' => null]);

    typePageText(pageTextEditor($page), $live, ['meta.summary' => 'In short'])->assertHasNoErrors();

    pageTextEditor($page)->mountAction('editPageText')->assertSet('mountedActions.0.data.translations.record-' . $live->id . '.meta.summary', 'In short');
});

it('changes the formatted heading of the page together with its title', function (?string $typed, ?string $kept): void {
    // Bug caught: a new title went live while visitors went on reading the old words in the big heading.
    [$page, $live] = pageWithText();
    $live->update(['meta' => [...(array) $live->meta, 'title_html' => 'Our <em>terms</em>']]);
    $row = 'mountedActions.0.data.translations.record-' . $live->id;

    $editor = pageTextEditor($page)->mountAction('editPageText')
        ->assertSet($row . '.meta.title_html', 'Our <em>terms</em>')
        ->set($row . '.title', 'House rules')
        ->assertMountedActionModalSee(__('capell-admin::button.use_new_title'));
    $editor->set($row . '.meta.title_html', $typed)->callMountedAction()->assertHasNoErrors();
    expect(data_get($live->refresh()->meta, 'title_html'))->toBe('Our <em>terms</em>');

    ContentLock::query()->delete();
    pageTextEditor($page)->callAction('publishPage')->assertHasNoErrors();

    expect($live->refresh()->title)->toBe('House rules')
        ->and(data_get($live->meta, 'title_html'))->toBe($kept)
        ->and(data_get($live->meta, 'label'))->toBe('Terms menu');
})->with([
    'formatted again' => ['House <em>rules</em>', 'House <em>rules</em>'],
    'formatting taken away' => [null, null],
]);
