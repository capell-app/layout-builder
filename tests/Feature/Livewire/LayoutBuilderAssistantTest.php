<?php

declare(strict_types=1);

use Capell\AIOrchestrator\Jobs\AnswerPageQuestionJob;
use Capell\AIOrchestrator\Models\AiGenerationRequest;
use Capell\AIOrchestrator\Providers\AIOrchestratorServiceProvider;
use Capell\AIOrchestrator\Settings\AIOrchestratorSettings;
use Capell\ContentSections\Models\Section;
use Capell\Core\Actions\ContentLocks\AcquireContentLockAction;
use Capell\Core\Enums\ExtensionStatusEnum;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\CapellExtension;
use Capell\Core\Models\ContentLock;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\EditorDraft\EditorDraftPart;
use Capell\LayoutBuilder\Tests\Fixtures\PersonOnSite;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Livewire\Features\SupportScriptsAndAssets\SupportScriptsAndAssets;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Structured\Response as StructuredResponse;
use Prism\Prism\ValueObjects\Meta;
use Prism\Prism\ValueObjects\Usage;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    test()->actingAsAdmin();
    config()->set('capell-layout-builder.editor_mode.default', 'layout_first');
    Queue::fake();
});

/** AI Orchestrator as a site has it that installed the package and saved a key and a monthly limit. */
function connectAssistant(string $key = 'sk-test-only', int $monthlyLimit = 10): void
{
    $package = dirname(__DIR__, 4) . '/ai-orchestrator';

    if (app()->getProviders(AIOrchestratorServiceProvider::class) === []) {
        CapellCore::registerPackage(AIOrchestratorServiceProvider::$packageName, path: $package);
        CapellCore::forcePackageInstalled(AIOrchestratorServiceProvider::$packageName);
        app()->register(AIOrchestratorServiceProvider::class);
        Artisan::call('migrate', ['--path' => $package . '/database/migrations', '--realpath' => true, '--force' => true]);
        test()->registerAndMigrateSettings(
            array_map(static fn (string $file): string => basename($file, '.php'), glob($package . '/database/settings/*.php') ?: []),
            $package . '/database/settings',
        );
        CapellExtension::query()->updateOrCreate(
            ['composer_name' => AIOrchestratorServiceProvider::$packageName],
            ['name' => 'AI Orchestrator', 'status' => ExtensionStatusEnum::Enabled, 'installed_at' => now()],
        );
    }

    $settings = resolve(AIOrchestratorSettings::class);
    $settings->ai_provider = 'openai';
    $settings->ai_api_key = $key;
    $settings->prompts = [...$settings->prompts, 'spend_monthly_budget' => $monthlyLimit];
    $settings->save();
    config(['prism.providers.openai.api_key' => '']);
    app()->instance('prism', new \Prism\Prism\Prism);
    app()->forgetScopedInstances();
}

/** @return array{Page, Layout, Widget} */
function assistantPage(): array
{
    $site = Site::factory()->createOne();
    $widget = Widget::factory()->create(['key' => 'hours', 'name' => 'Opening hours', 'meta' => [
        'heading' => 'When we open',
        'items' => [['label' => 'Monday', 'webhook' => 'Secret-Hook-Key 99']],
        'api_token' => 'Tok3n-Never-Sent',
        'features' => [['title' => 'Parking', 'access' => 'Tok3n In A List'], 'Open late'],
    ]]);
    Translation::factory()->translatable($widget)->create(['language_id' => $site->language_id, 'title' => 'Our hours']);
    $layout = Layout::factory()->site($site)->create(['containers' => [
        'header' => ['widgets' => [['type' => 'capell-app.auth-menu', 'data' => ['__capell' => ['state_version' => 1]]]]],
        'main' => ['widgets' => [['widget_key' => 'hours', 'occurrence' => 1]]],
    ]]);
    $page = Page::factory()->for($site)->createOne(['layout_id' => $layout->getKey()]);
    Translation::factory()->translatable($page)->create(['language_id' => $site->language_id, 'title' => 'Hartley and Daughter', 'content' => '<p>Handmade kitchens.</p>']);

    return [$page, $layout, $widget];
}

function openedEditor(Testable $editor): LayoutBuilder
{
    $component = $editor->instance();
    throw_unless($component instanceof LayoutBuilder, RuntimeException::class);

    return $component;
}

function editorWithAssistant(Page $page, Layout $layout, bool $fullScreen = true): Testable
{
    return Livewire::test(LayoutBuilder::class, ['layout' => $layout, 'page' => $page, 'fullScreen' => $fullScreen]);
}

it('shows no sign of an assistant without the package, without a key and outside the full-screen editor', function (): void {
    [$page, $layout] = assistantPage();
    editorWithAssistant($page, $layout)->assertDontSeeHtml('data-capell-assistant="editor"')->assertDontSeeHtml('data-layout-builder-action="assistant"');

    connectAssistant('');
    editorWithAssistant($page, $layout)->assertDontSeeHtml('data-capell-assistant="editor"')->assertDontSeeHtml('data-layout-builder-action="assistant"');

    connectAssistant();
    editorWithAssistant($page, $layout, fullScreen: false)->assertDontSeeHtml('data-capell-assistant="editor"');
    editorWithAssistant($page, $layout)
        ->assertSeeHtml('data-capell-assistant="editor"')
        ->assertSeeHtml('data-layout-builder-action="assistant"')
        ->assertSee('go to OpenAI')
        ->assertSee('hidden first');
});

/** What the page loads beside the editor. */
function assistantFilesOf(Page $page, Layout $layout, bool $fullScreen = true): string
{
    Livewire::flushState();
    Livewire::mount(LayoutBuilder::class, ['layout' => $layout, 'page' => $page, 'fullScreen' => $fullScreen]);

    return implode('', array_filter(SupportScriptsAndAssets::getAssets(), is_string(...)));
}

it('opens with AI Orchestrator in Composer and not installed in Capell', function (bool $fullScreen): void {
    $name = AIOrchestratorServiceProvider::$packageName;
    CapellCore::registerPackage($name, path: dirname(__DIR__, 4) . '/ai-orchestrator');
    CapellCore::forcePackageInstalled($name, false);
    app()->register(AIOrchestratorServiceProvider::class);
    [$page, $layout] = assistantPage();

    // What made this fail: the package is there with its views, and its script is not.
    expect(CapellCore::isPackageAvailable($name))->toBeTrue();

    editorWithAssistant($page, $layout, $fullScreen)->assertOk()->assertDontSeeHtml('data-capell-assistant="editor"');
    expect(assistantFilesOf($page, $layout, $fullScreen))->not->toContain('ai-orchestrator');
})->with(['full screen' => true, 'in the page form' => false]);

it('loads the script of the assistant where AI Orchestrator is installed', function (): void {
    connectAssistant();
    [$page, $layout] = assistantPage();

    expect(assistantFilesOf($page, $layout))->toContain('ai-orchestrator/assistant.js');
});

it('shows no assistant and sends nothing once AI Orchestrator is switched off, also with a key still stored', function (): void {
    connectAssistant();
    [$page, $layout] = assistantPage();
    $open = openedEditor(editorWithAssistant($page, $layout));
    CapellCore::forcePackageInstalled(AIOrchestratorServiceProvider::$packageName, false);

    editorWithAssistant($page, $layout)->assertDontSeeHtml('data-capell-assistant="editor"')->assertDontSeeHtml('data-layout-builder-action="assistant"');
    expect($open->askAssistant('When do you open?'))->toBe(['problem' => __('capell-layout-builder::assistant.gone')])
        ->and(AiGenerationRequest::query()->count())->toBe(0);
});

it('shows no assistant while AI has no monthly limit, and says so when the limit goes while the editor is open', function (): void {
    connectAssistant();
    [$page, $layout] = assistantPage();
    $editor = openedEditor(editorWithAssistant($page, $layout));

    connectAssistant(monthlyLimit: 0);
    editorWithAssistant($page, $layout)->assertDontSeeHtml('data-capell-assistant="editor"')->assertDontSeeHtml('data-layout-builder-action="assistant"');
    expect($editor->askAssistant('When do you open?'))->toBe(['problem' => __('capell-ai-orchestrator::assistant.problem_no_monthly_limit')])
        ->and(AiGenerationRequest::query()->count())->toBe(0);
});

it('answers from the words of the page, sends no setting of a widget and changes nothing', function (): void {
    connectAssistant();
    [$page, $layout] = assistantPage();
    $answer = ['answer' => 'You open on Monday.', 'suggestions' => [], 'changes' => []];
    Prism::fake([new StructuredResponse(collect(), json_encode($answer, JSON_THROW_ON_ERROR), $answer, FinishReason::Stop, new Usage(10, 5), new Meta('run', 'gpt-4o'))]);
    $tables = ['pages', 'translations', 'layouts', 'widgets', 'widget_assets'];
    $before = array_map(static fn (string $table): string => DB::table($table)->orderBy('id')->get()->toJson(), $tables);
    $editor = openedEditor(editorWithAssistant($page, $layout));

    $question = $editor->askAssistant('When do you open?')['id'] ?? 0;
    $sent = AiGenerationRequest::query()->whereKey($question)->sole()->payload['page'];

    expect($sent)->toContain('Hartley and Daughter')
        ->toContain('Handmade kitchens.')
        ->toContain('## Widget: Opening hours')
        ->toContain('When we open')
        ->toContain('Our hours')
        ->toContain('Monday')
        ->toContain('Parking')
        ->toContain('Open late')
        ->not->toContain('Tok3n')
        ->not->toContain('Secret-Hook')
        ->and($editor->readAssistantAnswer($question))->toBe(['waiting' => true]);

    new AnswerPageQuestionJob($question)->handle();

    expect($editor->readAssistantAnswer($question))->toBe(['answer' => 'You open on Monday.', 'suggestions' => [], 'changes' => [], 'leftOut' => false])
        ->and(array_map(static fn (string $table): string => DB::table($table)->orderBy('id')->get()->toJson(), $tables))->toBe($before);
});

it('refuses somebody who may no longer change the page', function (string $method, array $arguments): void {
    connectAssistant();
    [$page, $layout] = assistantPage();
    $editor = openedEditor(editorWithAssistant($page, $layout));
    test()->actingAs(User::factory()->createOne());

    expect(fn () => $editor->{$method}(...$arguments))->toThrow(AuthorizationException::class)
        ->and(AiGenerationRequest::query()->count())->toBe(0);
})->with([
    'asking' => ['askAssistant', ['Why?']],
    'reading an answer' => ['readAssistantAnswer', [1]],
    'stopping' => ['stopAssistant', [1]],
    'changing words' => ['changeWordsInDraft', [[]]],
]);

it('refuses a page of another site', function (): void {
    connectAssistant();
    [$page, $layout] = assistantPage();
    [$otherPage] = assistantPage();
    $editor = openedEditor(editorWithAssistant($page, $layout));
    $editor->page = $otherPage;

    expect(fn (): array => $editor->askAssistant('Why?'))->toThrow(AuthorizationException::class)
        ->and(AiGenerationRequest::query()->count())->toBe(0);
});

it('says so when the key was removed while the editor was open', function (): void {
    connectAssistant();
    [$page, $layout] = assistantPage();
    $editor = openedEditor(editorWithAssistant($page, $layout));
    connectAssistant('');

    expect($editor->askAssistant('Why?'))->toBe(['problem' => 'No AI service is connected any more. Nothing was sent.'])
        ->and(AiGenerationRequest::query()->count())->toBe(0);
});

/**
 * A page that visitors see, with a Hero, a widget with its own words, and a list with a section in it.
 *
 * @return array{page: Page, layout: Layout, widget: Widget, list: Widget, section: Section, marks: array<string, string>}
 */
function assistantLivePage(): array
{
    [$page, $layout, $widget] = assistantPage();
    $language = $page->site?->language_id;
    $words = $widget->translations()->sole();
    $words->update(['content' => '<p>Come in.</p><p>Tea is<br>free.</p>', 'meta' => ['summary' => 'Short <b>and</b> bold']]);
    Widget::factory()->create(['key' => 'hero-top', 'name' => 'Top of the page', 'meta' => []]);
    $list = Widget::factory()->create(['key' => 'reviews', 'name' => 'Reviews', 'meta' => []]);
    $layout->update(['containers' => [...(array) $layout->containers, 'main' => ['widgets' => array_map(static fn (string $key): array => ['widget_key' => $key, 'occurrence' => 1], ['hero-top', 'hours', 'reviews'])]]]);
    $page->update(['visible_from' => now()->subDay(), 'visible_until' => null]);
    $page->translations()->sole()->update(['meta' => ['hero_title' => 'Kitchens for life']]);
    $section = Section::factory()->create(['site_id' => $page->site_id, 'name' => 'Opening hours']);
    $sectionWords = Translation::factory()->translatable($section)->create(['language_id' => $language, 'title' => 'Open from nine', 'content' => '<p>See <a href="/map">the map</a>.</p>']);
    WidgetAsset::factory()->create([
        'widget_id' => $list->getKey(), 'pageable_type' => $page->getMorphClass(), 'pageable_id' => $page->getKey(),
        'container' => 'main', 'occurrence' => 1, 'asset_type' => $section->getMorphClass(), 'asset_id' => $section->getKey(), 'workspace_id' => 0,
    ]);

    return ['page' => $page->refresh(), 'layout' => $layout->refresh(), 'widget' => $widget->refresh(), 'list' => $list, 'section' => $section, 'marks' => [
        'title' => 't' . $words->id . '.title',
        'paragraphs' => 't' . $words->id . '.content',
        'field' => 'w' . $widget->id . '.meta.heading',
        'entry' => 'w' . $widget->id . '.meta.items.0.label',
        'item' => 't' . $sectionWords->id . '.title',
        'headline' => 'page.headline',
        'rich field' => 't' . $words->id . '.meta.summary',
        'rich text' => 't' . $sectionWords->id . '.content',
    ]];
}

it('sends the name of a linked page only when everybody can read that page on the website', function (): void {
    // Visitors do not see a card that links to a draft.
    connectAssistant();
    ['page' => $page, 'layout' => $layout, 'list' => $list] = assistantLivePage();
    SiteDomain::factory()->createOne(['site_id' => $page->site_id, 'language_id' => $page->site?->language_id]);

    foreach (['Our bakery' => null, 'Redundancies 2027' => PublishSentinel::draftValue()] as $name => $visibleFrom) {
        $linked = Page::factory()->withTranslations()->createOne(['site_id' => $page->site_id, 'name' => $name, 'visible_from' => $visibleFrom]);
        WidgetAsset::factory()->create([
            'widget_id' => $list->getKey(), 'pageable_type' => $page->getMorphClass(), 'pageable_id' => $page->getKey(),
            'container' => 'main', 'occurrence' => 1, 'asset_type' => $linked->getMorphClass(), 'asset_id' => $linked->getKey(), 'workspace_id' => 0,
        ]);
    }

    $question = openedEditor(editorWithAssistant($page, $layout))->askAssistant('What is missing on this page?')['id'] ?? 0;

    expect(AiGenerationRequest::query()->whereKey($question)->sole()->payload['page'])
        ->toContain('Our bakery')
        ->not->toContain('Redundancies 2027');
});

/** Everything visitors see, as it is stored. */
function assistantLiveRows(): string
{
    return implode("\n", array_map(static fn (string $table): string => DB::table($table)->orderBy('id')->get()->toJson(), ['pages', 'translations', 'layouts', 'widgets', 'widget_assets', 'sections']));
}

/** @return array<string, string> the words that can be changed, by their mark */
function assistantMarked(Testable $editor): array
{
    $question = openedEditor($editor)->askAssistant('Shorter, please')['id'] ?? 0;
    $words = AiGenerationRequest::query()->whereKey($question)->sole()->payload['words'];
    openedEditor($editor)->stopAssistant($question);

    return array_filter(is_array($words) ? $words : [], is_string(...));
}

/** @return array<string, mixed> */
function assistantPuts(Testable $editor, string $mark, string $old, string $text): array
{
    $answer = [];
    $editor->call('changeWordsInDraft', [['mark' => $mark, 'old' => $old, 'text' => $text]])
        ->assertReturned(function (array $returned) use (&$answer): bool {
            /** @var array<string, mixed> $returned */
            $answer = $returned;

            return true;
        });

    return $answer;
}

/** Jobs wait in the database for a worker, as on a site. */
function assistantRealQueue(): void
{
    Schema::dropIfExists('jobs');
    Schema::create('jobs', function (Blueprint $table): void {
        $table->id();
        $table->string('queue')->index();
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });
    config(['queue.default' => 'database', 'queue.connections.database' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 120, 'after_commit' => false]]);
    app()->forgetInstance('queue');
    Queue::clearResolvedInstances();
}

it('keeps suggested words in the draft, puts the old ones back with Undo, and leaves the live page alone', function (string $kind, string $old, string $new): void {
    connectAssistant();
    ['page' => $page, 'layout' => $layout, 'marks' => $marks] = assistantLivePage();
    $live = assistantLiveRows();
    $editor = editorWithAssistant($page, $layout);

    expect(assistantMarked($editor)[$marks[$kind]] ?? null)->toBe($old)
        ->and(PageDraft::of($page))->toBeNull()
        ->and(assistantPuts($editor, $marks[$kind], $old, $new))->toBe(['done' => [$marks[$kind] => $new]])
        ->and(json_encode(PageDraft::of($page)?->part(EditorDraftPart::KEY)))->toContain(explode("\n", $new)[0])
        ->and(assistantLiveRows())->toBe($live)
        ->and(assistantPuts($editor, $marks[$kind], $new, $old))->toBe(['done' => [$marks[$kind] => $old]])
        ->and(PageDraft::of($page)?->part(EditorDraftPart::KEY))->toBeNull()
        ->and(assistantLiveRows())->toBe($live);
})->with([
    'the title of a widget' => ['title', 'Our hours', 'When to come'],
    'paragraphs' => ['paragraphs', "Come in.\n\nTea is\nfree.", "Do come in.\n\nTea & cake are\nalways free."],
    'a field of a widget' => ['field', 'When we open', 'Open today'],
    'an entry of a list' => ['entry', 'Monday', 'Mondays'],
    'an item' => ['item', 'Open from nine', 'Open from ten'],
    'the heading a Hero shows' => ['headline', 'Kitchens for life', 'Kitchens, made here'],
]);

it('takes new words back that came with other spaces than a page is read with', function (string $kind, string $old, string $new, string $kept): void {
    // Bug caught: the new words were stored with their spaces and read back without, so Undo said that somebody had changed them.
    connectAssistant();
    ['page' => $page, 'layout' => $layout, 'marks' => $marks] = assistantLivePage();
    $editor = editorWithAssistant($page, $layout);

    expect(assistantPuts($editor, $marks[$kind], $old, $new))->toBe(['done' => [$marks[$kind] => $kept]])
        ->and(assistantPuts($editor, $marks[$kind], $kept, $old))->toBe(['done' => [$marks[$kind] => $old]])
        ->and(PageDraft::of($page)?->part(EditorDraftPart::KEY))->toBeNull();
})->with([
    'two spaces' => ['title', 'Our hours', 'Come in.  Sit down.', 'Come in. Sit down.'],
    'a space that does not break' => ['field', 'When we open', "From 9\u{A0}am", 'From 9 am'],
    'a space before a line end' => ['entry', 'Monday', "Monday \nto Friday", "Monday\nto Friday"],
]);

it('puts back with Undo exactly what was stored, also after the page went live in between', function (string $kind, string $stored, string $new): void {
    // Bug caught: Undo wrote the old words anew, so line ends and entities between them were lost, and long ones were refused.
    connectAssistant();
    ['page' => $page, 'layout' => $layout, 'widget' => $widget, 'marks' => $marks] = assistantLivePage();
    $words = $widget->translations()->sole();
    $pageWords = $page->translations()->sole();
    $read = static fn (): mixed => match ($kind) {
        'title' => $words->refresh()->title,
        'paragraphs' => $words->refresh()->content,
        'field' => data_get($widget->refresh()->meta, 'heading'),
        default => data_get($pageWords->refresh()->meta, 'hero'),
    };
    match ($kind) {
        'title' => $words->update(['title' => $stored]),
        'paragraphs' => $words->update(['content' => $stored]),
        'field' => $widget->update(['meta' => [...(array) $widget->meta, 'heading' => $stored]]),
        default => $pageWords->update(['meta' => ['hero' => $stored]]),
    };
    expect($read())->toBe($stored);
    $editor = editorWithAssistant($page->refresh(), $layout);
    $old = assistantMarked($editor)[$marks[$kind]] ?? '';

    expect(assistantPuts($editor, $marks[$kind], $old, $new))->toBe(['done' => [$marks[$kind] => $new]])
        ->and(assistantPuts($editor, $marks[$kind], $new, $old))->toBe(['done' => [$marks[$kind] => $old]])
        ->and(PageDraft::of($page)?->part(EditorDraftPart::KEY))->toBeNull()
        ->and(assistantPuts($editor, $marks[$kind], $old, $new))->toBe(['done' => [$marks[$kind] => $new]])
        ->and($read())->toBe($stored);

    $editor->callAction('publishPage')->assertHasNoErrors();
    expect($read())->not->toBe($stored)
        ->and(assistantPuts($editor, $marks[$kind], $new, $old))->toBe(['done' => [$marks[$kind] => $old]])
        ->and($read())->not->toBe($stored);

    $editor->callAction('publishPage')->assertHasNoErrors();
    expect($read())->toBe($stored);
})->with([
    'spaces around a title' => ['title', ' Our hours ', 'When to come'],
    'line ends and entities between paragraphs' => ['paragraphs', "<p>Come&nbsp;in.</p>\n<p>Tea is<br/>free &amp; hot, for &lt;b&gt;.</p>\n", 'Do come in.'],
    'a heading longer than a new one may be' => ['field', str_repeat('Open today ', 30) . 'and tomorrow', 'Open today'],
    'the paragraph a Hero shows' => ['headline', "<p>The baker's kitchen</p>", 'Kitchens, made here'],
]);

it('still takes kept words back when AI has no monthly limit any more', function (): void {
    connectAssistant();
    ['page' => $page, 'layout' => $layout, 'marks' => $marks] = assistantLivePage();
    $editor = editorWithAssistant($page, $layout);
    assistantPuts($editor, $marks['title'], 'Our hours', 'When to come');
    connectAssistant(monthlyLimit: 0);

    expect(assistantPuts($editor, $marks['title'], 'When to come', 'Our hours'))->toBe(['done' => [$marks['title'] => 'Our hours']])
        ->and(PageDraft::of($page)?->part(EditorDraftPart::KEY))->toBeNull();
});

it('gets its answer from a real queue worker while the editor shows a draft', function (): void {
    connectAssistant();
    ['page' => $page, 'layout' => $layout, 'marks' => $marks] = assistantLivePage();
    $answer = ['answer' => 'You open on Monday.', 'suggestions' => [], 'changes' => []];
    Prism::fake([new StructuredResponse(collect(), json_encode($answer, JSON_THROW_ON_ERROR), $answer, FinishReason::Stop, new Usage(10, 5), new Meta('run', 'gpt-4o'))]);
    assistantRealQueue();
    $editor = editorWithAssistant($page, $layout);
    assistantPuts($editor, $marks['title'], 'Our hours', 'When to come');
    $draft = PageDraft::of($page)?->revision;

    $editor->call('askAssistant', 'When do you open?');
    $question = AiGenerationRequest::query()->sole();
    expect($question->payload['page'])->toContain('When to come');
    $editor->call('readAssistantAnswer', $question->id)->assertReturned(['waiting' => true]);
    Artisan::call('queue:work', ['connection' => 'database', '--once' => true]);
    $editor->call('readAssistantAnswer', $question->id)->assertReturned(['answer' => 'You open on Monday.', 'suggestions' => [], 'changes' => [], 'leftOut' => false]);

    $editor->call('askAssistant', 'And on Sunday?')->call('stopAssistant', AiGenerationRequest::query()->sole()->id);

    expect(AiGenerationRequest::query()->count())->toBe(0)
        ->and(PageDraft::of($page)?->revision)->toBe($draft);
});

it('names a widget by its new words at once', function (): void {
    connectAssistant();
    ['page' => $page, 'layout' => $layout, 'marks' => $marks] = assistantLivePage();
    $editor = editorWithAssistant($page, $layout)->assertSee('Our hours');
    assistantPuts($editor, $marks['title'], 'Our hours', 'When to come');

    $editor->assertSee('When to come')->assertDontSee('Our hours');
});

it('puts live what was kept only when the person presses Publish', function (): void {
    connectAssistant();
    ['page' => $page, 'layout' => $layout, 'widget' => $widget, 'marks' => $marks] = assistantLivePage();
    $editor = editorWithAssistant($page, $layout);
    assistantPuts($editor, $marks['title'], 'Our hours', 'When to come');
    expect($widget->translations()->where('title', 'When to come')->count())->toBe(0);
    $editor->assertActionHidden('savePage')->callAction('publishPage')->assertHasNoErrors();

    expect($widget->translations()->where('title', 'When to come')->count())->toBe(1);
});

it('marks no words that hold more than plain text', function (): void {
    connectAssistant();
    ['page' => $page, 'layout' => $layout, 'marks' => $marks] = assistantLivePage();
    $editor = editorWithAssistant($page, $layout);

    expect(assistantMarked($editor))->not->toHaveKeys([$marks['rich field'], $marks['rich text']])
        ->and(assistantPuts($editor, $marks['rich text'], 'See the map.', 'See us.'))->toHaveKey('problem')
        ->and(PageDraft::of($page))->toBeNull();
});

it('offers the changes of an answer with the name of their place, and says when some cannot be made', function (): void {
    connectAssistant();
    ['page' => $page, 'layout' => $layout, 'marks' => $marks] = assistantLivePage();
    $answer = ['answer' => 'Shorter now.', 'suggestions' => [], 'changes' => [['mark' => $marks['title'], 'text' => 'Hours'], ['mark' => $marks['item'], 'text' => str_repeat('long ', 60)]]];
    Prism::fake([new StructuredResponse(collect(), json_encode($answer, JSON_THROW_ON_ERROR), $answer, FinishReason::Stop, new Usage(10, 5), new Meta('run', 'gpt-4o'))]);
    $editor = openedEditor(editorWithAssistant($page, $layout));
    $question = $editor->askAssistant('Shorter, please')['id'] ?? 0;
    new AnswerPageQuestionJob($question)->handle();

    expect($editor->readAssistantAnswer($question))->toBe(['answer' => 'Shorter now.', 'suggestions' => [], 'changes' => [
        ['mark' => $marks['title'], 'old' => 'Our hours', 'text' => 'Hours', 'label' => 'Opening hours: Heading'],
    ], 'leftOut' => true]);
});

it('leaves words alone that are not as they were, not on this page or not plain', function (Closure $change): void {
    connectAssistant();
    $fixture = assistantLivePage();
    $other = assistantPage()[2]->translations()->sole();
    $editor = editorWithAssistant($fixture['page'], $fixture['layout']);
    $live = assistantLiveRows();
    [$mark, $old, $text] = $change($fixture['marks'], 't' . $other->id . '.title');

    expect(assistantPuts($editor, $mark, $old, $text))->toBe(['done' => [], 'problem' => __('capell-layout-builder::assistant.words_changed_since')])
        ->and(PageDraft::of($fixture['page']))->toBeNull()
        ->and(assistantLiveRows())->toBe($live);
})->with([
    'somebody changed them' => [fn (array $marks): array => [$marks['title'], 'Older hours', 'Hours']],
    'a page of another site' => [fn (array $marks, string $other): array => [$other, 'Our hours', 'Hours']],
    'a setting beside the words' => [fn (array $marks): array => [str_replace('heading', 'api_token', $marks['field']), 'Tok3n-Never-Sent', 'Hours']],
    'HTML' => [fn (array $marks): array => [$marks['title'], 'Our hours', '<b>Hours</b>']],
    'nothing' => [fn (array $marks): array => [$marks['title'], 'Our hours', ' ']],
]);

it('only answers while somebody else holds the page, and changes nothing then', function (): void {
    connectAssistant();
    ['page' => $page, 'layout' => $layout, 'marks' => $marks] = assistantLivePage();
    $editor = editorWithAssistant($page, $layout);
    ContentLock::query()->delete();
    AcquireContentLockAction::run($page, User::factory()->createOne());

    expect(assistantPuts($editor, $marks['title'], 'Our hours', 'Hours'))->toBe(['done' => [], 'problem' => __('capell-layout-builder::message.theme_page_locked')])
        ->and(PageDraft::of($page))->toBeNull()
        ->and(assistantMarked(editorWithAssistant($page, $layout)))->toBe([]);
});

it('changes nothing over a draft that somebody saved since, and names them', function (): void {
    connectAssistant();
    ['page' => $page, 'layout' => $layout, 'marks' => $marks] = assistantLivePage();
    $editor = editorWithAssistant($page, $layout);
    $person = User::query()->findOrFail(auth()->id());
    ContentLock::query()->delete();
    test()->actingAsAdmin();
    auth()->user()?->forceFill(['name' => 'Ada'])->save();
    assistantPuts(editorWithAssistant($page, $layout), $marks['item'], 'Open from nine', 'Open from ten');
    ContentLock::query()->delete();
    test()->actingAs($person);
    $draft = PageDraft::of($page)?->revision;

    expect(assistantPuts($editor, $marks['title'], 'Our hours', 'Hours')['problem'] ?? '')->toContain('Ada')
        ->and(PageDraft::of($page)?->revision)->toBe($draft);
});

it('lets somebody who may not change layouts keep new words of an item, and none of a widget', function (): void {
    connectAssistant();
    ['page' => $page, 'layout' => $layout, 'marks' => $marks] = assistantLivePage();
    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    PersonOnSite::signIn(test()->createUser(), Site::query()->findOrFail($page->site_id), RoleTemplate::Editor, [['view', 'Section'], ['update', 'Section']]);
    $editor = editorWithAssistant($page, $layout);

    expect(assistantPuts($editor, $marks['title'], 'Our hours', 'Hours'))->toHaveKey('problem')
        ->and(PageDraft::of($page))->toBeNull()
        ->and(assistantMarked($editor))->toHaveKey($marks['item'])->not->toHaveKeys([$marks['title'], $marks['field']])
        ->and(assistantPuts($editor, $marks['item'], 'Open from nine', 'Open from ten'))->toBe(['done' => [$marks['item'] => 'Open from ten']]);
});

it('only answers in the page form and on the layout screen', function (): void {
    connectAssistant();
    ['page' => $page, 'layout' => $layout, 'marks' => $marks] = assistantLivePage();
    $live = assistantLiveRows();

    expect(assistantPuts(editorWithAssistant($page, $layout, fullScreen: false), $marks['title'], 'Our hours', 'Hours'))
        ->toBe(['done' => [], 'problem' => __('capell-layout-builder::assistant.words_not_here')])
        ->and(assistantLiveRows())->toBe($live);
});

it('marks no words of a headline that visitors see in its formatted form', function (): void {
    // Bug caught: the assistant changes the plain words, says it is done, and visitors go on reading the old heading.
    connectAssistant();
    ['page' => $page, 'layout' => $layout, 'marks' => $marks] = assistantLivePage();
    $page->translations()->sole()->update(['meta' => ['hero_title' => 'Kitchens for life', 'hero_title_html' => 'Kitchens <em>for life</em>']]);

    expect(assistantMarked(editorWithAssistant($page, $layout)))->not->toHaveKey($marks['headline'])->not->toBeEmpty();
});
