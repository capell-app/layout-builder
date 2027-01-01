<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Console\Commands;

use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\LayoutBuilder\Actions\MakeWidgetAction;
use Capell\LayoutBuilder\Enums\LayoutTypeEnum;
use Capell\LayoutBuilder\Models\Widget;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Scaffolds a Layout Builder widget view (and, with --livewire, its component), the provider that registers
 * its renderable and a test that renders it, and stores the widget, so a site builder or an agent can place a
 * working, tested widget after one command. The seeder snippet it prints makes the same widget on another server.
 */
final class MakeWidgetCommand extends Command
{
    protected $signature = 'capell:make:widget
        {name : The widget name, for example PricingTable}
        {--livewire : Also create a Livewire component and its view}
        {--force : Overwrite files that already exist}';

    protected $description = 'Create a Layout Builder widget you can place on a page, with its view and its test';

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
        $this->storeWidget(Str::studly($name));
        $this->line(__('capell-layout-builder::message.make_widget_register'));
        $this->newLine();
        $this->line($result->seederSnippet);
        $this->newLine();
        $this->components->info(__('capell-layout-builder::message.make_widget_edit_next', ['path' => Str::after($result->viewPath, base_path() . DIRECTORY_SEPARATOR)]));

        return self::SUCCESS;
    }

    /** A widget can be placed only once it is stored. One that is there already may be on pages, so it stays as it is. */
    private function storeWidget(string $studly): void
    {
        $key = Str::kebab($studly);
        $name = Str::headline($studly);

        try {
            if (Widget::query()->where('key', $key)->exists()) {
                $this->components->info(__('capell-layout-builder::message.make_widget_record_kept', ['key' => $key]));

                return;
            }

            $blueprint = Blueprint::query()->firstOrCreate(
                ['type' => LayoutTypeEnum::Widget->value, 'key' => $key],
                // Without the configurator the widget's form has no title and no text to write in.
                ['name' => $name, 'status' => true, 'admin' => ['type_configurator' => 'Widget']],
            );

            $widget = Widget::query()->create([
                'blueprint_id' => $blueprint->getKey(),
                'key' => $key,
                'name' => $name,
                'status' => true,
                'component' => 'widgets.' . $key,
            ]);

            foreach (Language::query()->get() as $language) {
                $widget->translations()->create(['language_id' => $language->getKey(), 'title' => $name]);
            }
        } catch (QueryException $queryException) {
            // The files are written and useful without a database, for example before the first migration.
            $this->components->warn(__('capell-layout-builder::message.make_widget_record_missing', ['reason' => $queryException->getPrevious()?->getMessage() ?? $queryException->getMessage()]));

            return;
        }

        $this->components->info(__('capell-layout-builder::message.make_widget_record_created', ['name' => $name]));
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
