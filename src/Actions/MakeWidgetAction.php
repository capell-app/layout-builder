<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions;

use Capell\LayoutBuilder\Data\WidgetScaffoldData;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;

/**
 * @method static WidgetScaffoldData run(string $name, ?string $viewsDirectory = null, bool $livewire = false, bool $force = false)
 */
class MakeWidgetAction
{
    use AsFake;
    use AsObject;

    public function handle(string $name, ?string $viewsDirectory = null, bool $livewire = false, bool $force = false): WidgetScaffoldData
    {
        $studly = Str::studly($name);

        throw_if($studly === '', RuntimeException::class, 'Widget name is required.');

        $kebab = Str::kebab($studly);
        $headline = Str::headline($studly);

        $viewDirectory = $viewsDirectory ?? resource_path('views/components/widgets');
        $viewPath = $viewDirectory . DIRECTORY_SEPARATOR . $kebab . '.blade.php';

        $created = false;

        if (! is_dir($viewDirectory)) {
            mkdir($viewDirectory, 0755, true);
        }

        if ($force || ! file_exists($viewPath)) {
            $stubPath = __DIR__ . '/../../stubs/widget.view.stub';
            // capell-security-scan: local-stream reads a widget stub shipped in this package's stubs directory
            $stub = (string) file_get_contents($stubPath);

            $contents = str_replace(
                ['{{ class }}', '{{ name }}'],
                [$studly, $kebab],
                $stub,
            );

            file_put_contents($viewPath, $contents);

            $created = true;
        }

        if ($livewire) {
            $this->writeLivewireFiles($studly, $kebab, $force);
        }

        $providerPath = app_path('Providers/Widgets/' . $studly . 'WidgetServiceProvider.php');
        $providerRegistered = $this->writeServiceProvider($providerPath, $studly, $kebab, $force);

        return new WidgetScaffoldData(
            viewPath: $viewPath,
            created: $created,
            providerPath: $providerPath,
            providerRegistered: $providerRegistered,
            seederSnippet: $this->seederSnippet($kebab, $headline),
        );
    }

    public function seederSnippet(string $kebab, string $headline): string
    {
        return <<<PHP
            use Capell\Core\Models\Blueprint;
            use Capell\Core\Models\Language;
            use Capell\LayoutBuilder\Models\Widget;

            \$type = Blueprint::firstOrCreate(
                ['type' => 'widget', 'key' => '{$kebab}'],
                ['name' => '{$headline}', 'status' => true, 'admin' => ['type_configurator' => 'Widget']],
            );

            \$widget = Widget::firstOrCreate(
                ['blueprint_id' => \$type->id, 'key' => '{$kebab}'],
                [
                    'name' => '{$headline}',
                    'status' => true,
                    'meta' => ['component' => 'widgets.{$kebab}'],
                ],
            );

            foreach (Language::all() as \$language) {
                \$widget->translations()->firstOrCreate(['language_id' => \$language->id], ['title' => '{$headline}']);
            }
            PHP;
    }

    /**
     * A widget record only names its component. Without a `layout-widget` renderable registered under that
     * name on every boot the widget cannot render, so the scaffold ships the provider that registers it.
     */
    private function writeServiceProvider(string $path, string $studly, string $kebab, bool $force): bool
    {
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        if ($force || ! file_exists($path)) {
            file_put_contents($path, str_replace(
                ['{{ class }}', '{{ name }}'],
                [$studly, $kebab],
                // capell-security-scan: local-stream reads a widget stub shipped in this package's stubs directory
                (string) file_get_contents(__DIR__ . '/../../stubs/widget.provider.stub'),
            ));
        }

        return ServiceProvider::addProviderToBootstrapFile(
            'App\\Providers\\Widgets\\' . $studly . 'WidgetServiceProvider',
            app()->getBootstrapProvidersPath(),
        );
    }

    private function writeLivewireFiles(string $studly, string $kebab, bool $force): void
    {
        $classDirectory = app_path('Livewire/Widgets');
        $viewDirectory = resource_path('views/widgets/livewire');

        if (! is_dir($classDirectory)) {
            mkdir($classDirectory, 0755, true);
        }

        if (! is_dir($viewDirectory)) {
            mkdir($viewDirectory, 0755, true);
        }

        $classPath = $classDirectory . DIRECTORY_SEPARATOR . $studly . 'Widget.php';
        $viewPath = $viewDirectory . DIRECTORY_SEPARATOR . $kebab . '.blade.php';

        if ($force || ! file_exists($classPath)) {
            file_put_contents($classPath, str_replace(
                ['{{ class }}', '{{ view }}'],
                [$studly . 'Widget', 'widgets.livewire.' . $kebab],
                (string) file_get_contents(__DIR__ . '/../../stubs/widget.livewire.stub'),
            ));
        }

        if ($force || ! file_exists($viewPath)) {
            file_put_contents($viewPath, (string) file_get_contents(__DIR__ . '/../../stubs/widget.livewire-view.stub'));
        }
    }
}
