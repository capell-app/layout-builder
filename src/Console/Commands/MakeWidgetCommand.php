<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Console\Commands;

use Capell\LayoutBuilder\Actions\MakeWidgetAction;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Scaffolds a Layout Builder widget view (and, with --livewire, its component), the provider that registers
 * its renderable and a test that renders it, then prints the seeder snippet that creates the widget record, so a site builder or an agent gets a
 * working, tested widget in one command.
 */
final class MakeWidgetCommand extends Command
{
    protected $signature = 'capell:make:widget
        {name : The widget name, for example PricingTable}
        {--livewire : Also create a Livewire component and its view}
        {--force : Overwrite files that already exist}';

    protected $description = 'Create a Layout Builder widget view and its test, and print the seeder snippet that registers it';

    public function handle(): int
    {
        $name = $this->argument('name');

        // The name becomes a file name in the views, Livewire and tests directories, so a path separator or dot
        // must never reach MakeWidgetAction.
        if (! is_string($name) || preg_match('/\A[A-Za-z][A-Za-z0-9]*\z/', Str::studly($name)) !== 1) {
            $this->components->error(__('capell-layout-builder::message.make_widget_name_required'));

            return self::FAILURE;
        }

        $force = (bool) $this->option('force');
        $result = MakeWidgetAction::run($name, null, (bool) $this->option('livewire'), $force);

        $this->components->info($result->created
            ? __('capell-layout-builder::message.make_widget_created', ['path' => $result->viewPath])
            : __('capell-layout-builder::message.make_widget_kept', ['path' => $result->viewPath]));
        if ($result->providerRegistered) {
            $this->components->info(__('capell-layout-builder::message.make_widget_provider_registered', ['path' => $result->providerPath]));
        } else {
            $this->components->warn(__('capell-layout-builder::message.make_widget_provider_unregistered', ['path' => $result->providerPath]));
        }

        $this->writeTest(Str::studly($name), $force);
        $this->line(__('capell-layout-builder::message.make_widget_register'));
        $this->newLine();
        $this->line($result->seederSnippet);

        return self::SUCCESS;
    }

    private function writeTest(string $studly, bool $force): void
    {
        $testPath = base_path('tests/Feature/Widgets/' . $studly . 'WidgetTest.php');

        if (! $force && File::exists($testPath)) {
            $this->components->info(__('capell-layout-builder::message.make_widget_test_kept', ['path' => $testPath]));

            return;
        }

        // Apps without Pest (the Capell skeleton uses PHPUnit) get a PHPUnit class instead of a Pest closure.
        $stub = File::exists(base_path('tests/Pest.php')) ? 'widget.test.stub' : 'widget.phpunit-test.stub';

        File::ensureDirectoryExists(dirname($testPath));
        File::put($testPath, str_replace(
            ['{{ class }}', '{{ name }}', '{{ snake }}', '{{ headline }}'],
            [$studly, Str::kebab($studly), Str::snake($studly), Str::headline($studly)],
            File::get(__DIR__ . '/../../../stubs/' . $stub),
        ));

        $this->components->info(__('capell-layout-builder::message.make_widget_test_created', ['path' => $testPath]));
    }
}
