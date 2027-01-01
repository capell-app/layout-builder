<?php

declare(strict_types=1);

use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\LayoutBuilder\Enums\WidgetGeneralFieldEnum;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\Widgets\WidgetPickerCopyRegistry;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/**
 * @param  array<string, mixed>  $options
 * @return list<array<mixed>>
 */
function listedWidgets(array $options = []): array
{
    expect(Artisan::call('capell:widgets:list', ['--json' => true, ...$options]))->toBe(0);
    $decoded = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    if (! is_array($decoded)) {
        throw new RuntimeException('capell:widgets:list --json did not print a JSON list.');
    }

    return array_values(array_filter($decoded, is_array(...)));
}

beforeEach(function (): void {
    $this->originalBasePath = base_path();
    $this->originalAppPath = app_path();
    $this->originalBootstrapPath = app()->bootstrapPath();
    $this->originalLangPath = lang_path();
    $this->widgetApplicationPath = sys_get_temp_dir() . '/widget-commands-' . bin2hex(random_bytes(8));
    $this->widgetViews = $this->widgetApplicationPath . '/resources/views/components/widgets';
    File::ensureDirectoryExists($this->widgetApplicationPath . '/bootstrap');
    File::put($this->widgetApplicationPath . '/composer.json', '{"autoload":{"psr-4":{"App\\\\":"app/"}}}');
    File::put($this->widgetApplicationPath . '/bootstrap/providers.php', "<?php\n\nreturn [];\n");

    app()->useAppPath($this->widgetApplicationPath . '/app');
    app()->setBasePath($this->widgetApplicationPath);
    app()->useBootstrapPath($this->widgetApplicationPath . '/bootstrap');
});

afterEach(function (): void {
    app()->useAppPath($this->originalAppPath);
    app()->setBasePath($this->originalBasePath);
    app()->useBootstrapPath($this->originalBootstrapPath);
    app()->useLangPath($this->originalLangPath);
    File::deleteDirectory($this->widgetApplicationPath);
});

// Outcome: the files the command writes into an app, and the seeder lines it prints, are its whole result.
it('creates a widget view and a PHPUnit test in an app without Pest, and prints the seeder snippet', function (): void {
    File::delete(base_path('tests/Pest.php'));

    expect(Artisan::call('capell:make:widget', ['name' => 'PricingTable']))->toBe(0);

    $testPath = base_path('tests/Feature/Widgets/PricingTableWidgetTest.php');
    $lint = Process::run([PHP_BINARY, '-l', $testPath]);

    expect(Artisan::output())->toContain('Created the widget view')
        ->toContain('Created the widget test')
        ->toContain("['type' => 'widget', 'key' => 'pricing-table']")
        ->toContain("'meta' => ['component' => 'widgets.pricing-table']")
        ->and(File::get($testPath))
        ->toContain('final class PricingTableWidgetTest extends TestCase')
        ->toContain('public function test_it_renders_the_pricing_table_widget(): void')
        ->toContain("view('components.widgets.pricing-table'")
        ->not->toContain('it(')
        ->and($lint->successful())->toBeTrue($lint->output() . $lint->errorOutput());

    // The generated test's render passes against the generated view.
    expect(view()->file(resource_path('views/components/widgets/pricing-table.blade.php'), ['widget' => (object) ['translation' => (object) ['title' => 'Pricing Table', 'content' => '']]])->render())
        ->toContain('capell-layout-widget-pricing-table')
        ->toContain('Pricing Table');
});

it('makes a widget that renders on a layout after following the command, seeder and placement', function (): void {
    Language::factory()->create();

    expect(Artisan::call('capell:make:widget', ['name' => 'OpeningHours']))->toBe(0);
    $output = Artisan::output();

    // What a fresh request does: boot every provider listed in bootstrap/providers.php.
    $providers = require app()->getBootstrapProvidersPath();
    expect($providers)->toBe(['App\\Providers\\Widgets\\OpeningHoursWidgetServiceProvider']);
    require app_path('Providers/Widgets/OpeningHoursWidgetServiceProvider.php');
    app()->register($providers[0]);
    view()->addLocation(resource_path('views'));
    Blade::anonymousComponentPath(resource_path('views/components'));

    $seederPath = base_path('seed.php');
    // What somebody copies: from the first line of the snippet to the last, without the message after it.
    $snippet = substr($output, (int) strpos($output, 'use Capell'));
    File::put($seederPath, "<?php\n" . substr($snippet, 0, (int) strrpos($snippet, "}\n") + 2));
    require $seederPath;

    $widget = Widget::query()->where('key', 'opening-hours')->sole();

    expect($widget->getComponent())->toBe('widgets.opening-hours')
        ->and(Blade::render('<x-dynamic-component :component="$component" :$widget />', ['component' => $widget->getComponent(), 'widget' => $widget]))
        ->toContain('capell-layout-widget-opening-hours')
        ->toContain('Opening Hours')
        // The form offers only what the view prints.
        ->and(resolve(WidgetPickerCopyRegistry::class)->drawnBy('widgets.opening-hours'))->toBe([WidgetGeneralFieldEnum::Words]);
});

it('makes a widget that can be placed at once', function (): void {
    expect(Artisan::call('capell:make:widget', ['name' => 'OpeningHours']))->toBe(0);

    expect(listedWidgets())->toHaveCount(1)
        ->and(listedWidgets()[0])->toMatchArray([
            'key' => 'opening-hours',
            'name' => 'Opening Hours',
            'component' => 'widgets.opening-hours',
            'enabled' => true,
        ]);
});

it('gives the new widget a title and a text that its page prints safely', function (): void {
    $language = Language::factory()->create();

    expect(Artisan::call('capell:make:widget', ['name' => 'OpeningHours']))->toBe(0);

    $widget = Widget::query()->where('key', 'opening-hours')->sole();
    $words = $widget->translations()->where('language_id', $language->id)->sole();

    expect(data_get($widget, 'blueprint.admin.type_configurator') === 'Widget')->toBeTrue();
    expect($words->title === 'Opening Hours')->toBeTrue();

    $words->update(['title' => 'Open <b>late</b>', 'content' => '<p>Until ten</p><script>alert(1)</script>']);
    $widget->setRelation('translation', $words->refresh());

    view()->addLocation(resource_path('views'));
    Blade::anonymousComponentPath(resource_path('views/components'));

    expect(Blade::render('<x-widgets.opening-hours :$widget />', ['widget' => $widget]))
        ->toContain('Open &lt;b&gt;late&lt;/b&gt;')
        ->toContain('<p>Until ten</p>')
        ->not->toContain('<script>');
});

it('leaves a widget that already has the key as it is', function (): void {
    $blueprint = Blueprint::query()->create(['type' => 'widget', 'key' => 'opening-hours', 'name' => 'Hours', 'status' => true]);
    $widget = Widget::query()->create(['blueprint_id' => $blueprint->id, 'key' => 'opening-hours', 'name' => 'Our hours', 'status' => false, 'component' => 'widgets.our-own']);

    $this->artisan('capell:make:widget', ['name' => 'OpeningHours', '--force' => true])->assertSuccessful();

    $kept = Widget::query()->where('key', 'opening-hours')->sole();

    expect($kept->is($widget))->toBeTrue()
        ->and($kept->name)->toBe('Our hours')
        ->and($kept->getMetaComponent())->toBe('widgets.our-own')
        ->and((bool) $kept->status)->toBeFalse();
});

it('writes the files of a widget where the database cannot be reached', function (): void {
    $connection = config('database.default');
    config([
        'database.connections.unreachable' => ['driver' => 'sqlite', 'database' => $this->widgetApplicationPath . '/missing.sqlite', 'prefix' => ''],
        'database.default' => 'unreachable',
    ]);

    try {
        $exitCode = Artisan::call('capell:make:widget', ['name' => 'OpeningHours']);
    } finally {
        config(['database.default' => $connection]);
    }

    expect($exitCode)->toBe(0)
        ->and(File::exists(resource_path('views/components/widgets/opening-hours.blade.php')))->toBeTrue()
        ->and(Widget::query()->where('key', 'opening-hours')->exists())->toBeFalse();
});

it('warns when there is no bootstrap providers file to register the widget in', function (): void {
    File::delete(app()->getBootstrapProvidersPath());

    $this->artisan('capell:make:widget', ['name' => 'PricingTable'])
        ->expectsOutputToContain('Register that provider yourself')
        ->assertSuccessful();
});

it('creates a Pest test in an app that uses Pest', function (): void {
    File::ensureDirectoryExists(base_path('tests'));
    File::put(base_path('tests/Pest.php'), "<?php\n");

    expect(Artisan::call('capell:make:widget', ['name' => 'PricingTable']))->toBe(0);

    $testPath = base_path('tests/Feature/Widgets/PricingTableWidgetTest.php');
    $lint = Process::run([PHP_BINARY, '-l', $testPath]);

    expect(File::get($testPath))
        ->toContain("it('renders the pricing-table widget'")
        ->not->toContain('extends TestCase')
        ->and($lint->successful())->toBeTrue($lint->output() . $lint->errorOutput());
});

it('keeps an existing widget view unless forced, and adds a Livewire component on request', function (): void {
    File::ensureDirectoryExists($this->widgetViews);
    File::put($this->widgetViews . '/pricing-table.blade.php', 'hand-edited');
    File::ensureDirectoryExists(base_path('tests/Feature/Widgets'));
    File::put(base_path('tests/Feature/Widgets/PricingTableWidgetTest.php'), 'hand-edited test');

    $this->artisan('capell:make:widget', ['name' => 'PricingTable'])
        ->expectsOutputToContain('Kept the existing widget view')
        ->expectsOutputToContain('Kept the existing widget test')
        ->assertSuccessful();
    expect(File::get(resource_path('views/components/widgets/pricing-table.blade.php')))->toBe('hand-edited')
        ->and(File::get(base_path('tests/Feature/Widgets/PricingTableWidgetTest.php')))->toBe('hand-edited test');

    $this->artisan('capell:make:widget', ['name' => 'PricingTable', '--force' => true, '--livewire' => true])
        ->expectsOutputToContain('Created the widget view')
        ->assertSuccessful();
    expect(File::get(resource_path('views/components/widgets/pricing-table.blade.php')))->not->toBe('hand-edited')
        ->and(File::exists(app_path('Livewire/Widgets/PricingTableWidget.php')))->toBeTrue();
});

it('refuses a widget name that is empty or would leave the widgets directory', function (string $name): void {
    $this->artisan('capell:make:widget', ['name' => $name])
        ->expectsOutputToContain('Name the widget')
        ->assertFailed();

    $written = [
        ...File::glob(resource_path('*vil*')),
        ...File::glob(resource_path('views/*vil*')),
        ...File::glob(resource_path('views/widgets/*vil*')),
        ...File::glob(resource_path('views/components/widgets/*vil*')),
        ...File::glob(app_path('Providers/Widgets/*vil*')),
        ...File::glob(base_path('*vil*')),
        ...File::glob(base_path('tests/*vil*')),
        ...File::glob(base_path('tests/Feature/*vil*')),
        ...File::glob(base_path('tests/Feature/Widgets/*vil*')),
    ];

    expect($written)->toBe([]);
})->with(['---', '../Evil', '../../Evil', 'Evil.Widget', '9Lives']);

it('lists only the widgets the site can render now, and every widget with --all', function (): void {
    $blueprint = Blueprint::query()->create(['type' => 'widget', 'key' => 'pricing-table', 'name' => 'Pricing table', 'status' => true]);
    $disabledBlueprint = Blueprint::query()->create(['type' => 'widget', 'key' => 'disabled-blueprint', 'name' => 'Disabled blueprint', 'status' => false]);
    $hiddenBlueprint = Blueprint::query()->create(['type' => 'widget', 'key' => 'hidden-blueprint', 'name' => 'Hidden blueprint', 'status' => true, 'meta' => ['accessible' => false]]);

    Widget::query()->create(['blueprint_id' => $blueprint->id, 'key' => 'pricing-table', 'name' => '<info>Pricing</info> & co', 'status' => true, 'meta' => ['component' => 'widgets.pricing-table']]);
    Widget::query()->create(['blueprint_id' => $blueprint->id, 'key' => 'disabled-widget', 'name' => 'Disabled widget', 'status' => false]);
    Widget::query()->create(['blueprint_id' => $disabledBlueprint->id, 'key' => 'on-disabled-blueprint', 'name' => 'On a disabled blueprint', 'status' => true]);
    Widget::query()->create(['blueprint_id' => $hiddenBlueprint->id, 'key' => 'on-hidden-blueprint', 'name' => 'On a hidden blueprint', 'status' => true]);
    Widget::query()->create(['blueprint_id' => $blueprint->id, 'key' => 'not-yet-visible', 'name' => 'Not yet visible', 'status' => true, 'visible_from' => now()->addDay()]);
    Widget::query()->create(['blueprint_id' => $blueprint->id, 'key' => 'expired', 'name' => 'Expired', 'status' => true, 'visible_until' => now()->subDay()]);

    $usable = collect(listedWidgets());
    $all = collect(listedWidgets(['--all' => true]));

    expect($usable->pluck('key')->all())->toBe(['pricing-table'])
        ->and($usable->first())->toMatchArray([
            'name' => '<info>Pricing</info> & co',
            'blueprint' => 'pricing-table',
            'component' => 'widgets.pricing-table',
            'livewire' => false,
            'enabled' => true,
        ])
        ->and($all->pluck('key')->sort()->values()->all())->toBe([
            'disabled-widget',
            'expired',
            'not-yet-visible',
            'on-disabled-blueprint',
            'on-hidden-blueprint',
            'pricing-table',
        ]);
});
