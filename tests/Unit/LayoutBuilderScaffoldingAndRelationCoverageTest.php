<?php

declare(strict_types=1);

use Capell\Core\Data\Makers\MakerInputData;
use Capell\Core\Enums\LayoutEnum;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Translation;
use Capell\LayoutBuilder\Actions\InstallPackageAction;
use Capell\LayoutBuilder\Actions\MakeWidgetAction;
use Capell\LayoutBuilder\Actions\SaveFormComponentRelationshipAction;
use Capell\LayoutBuilder\Enums\LayoutTypeEnum;
use Capell\LayoutBuilder\Enums\WidgetTypeEnum;
use Capell\LayoutBuilder\Filament\Components\Forms\Layout\LayoutTab;
use Capell\LayoutBuilder\Filament\Resources\Widgets\RelationManagers\LayoutsRelationManager;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\Makers\LayoutBuilderWidgetMaker;
use Capell\LayoutBuilder\Tests\Fixtures\LayoutBuilderAssetsRepeaterHarness;
use Capell\LayoutBuilder\Tests\Fixtures\LayoutBuilderCoverageSchemaHarness;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Contracts\CanEntangleWithSingularRelationships;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Schema;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Filesystem\Filesystem;

// Outcome: the files the scaffold writes into an app are its whole result.
it('scaffolds renderable widget views and an idempotent registration seeder', function (): void {
    $name = 'Coverage Spotlight';
    $kebab = str($name)->studly()->kebab()->toString();
    $directory = sys_get_temp_dir() . '/widget-scaffold-' . bin2hex(random_bytes(8));
    $previousAppPath = app_path();
    $previousBasePath = base_path();
    app()->useAppPath($directory . '/app');
    app()->setBasePath($directory);
    try {
        $viewDirectory = $directory . '/views';
        $result = MakeWidgetAction::run($name, $viewDirectory, livewire: true, force: true);
        $classPath = app_path('Livewire/Widgets/' . str($name)->studly()->toString() . 'Widget.php');
        $livewireViewPath = resource_path('views/widgets/livewire/' . $kebab . '.blade.php');
        expect($result->created)->toBeTrue()
            ->and($result->viewPath)->toBe($viewDirectory . DIRECTORY_SEPARATOR . $kebab . '.blade.php')
            ->and(view()->file($result->viewPath, ['widget' => new Widget()->setRelation('translation', new Translation(['title' => 'Editor supplied title']))])->render())->toContain('Editor supplied title')
            ->and($classPath)->toBeFile()
            ->and(view()->file($livewireViewPath, ['slot' => 'Livewire supplied content'])->render())->toContain('Livewire supplied content');
        $seederPath = $directory . '/seed.php';
        file_put_contents($seederPath, "<?php\n" . $result->seederSnippet);
        require $seederPath;
        $firstWidgetId = Widget::query()->where('key', $kebab)->sole()->getKey();
        require $seederPath;
        $type = Blueprint::query()->where('type', 'widget')->where('key', $kebab)->sole();
        $widget = Widget::query()->where('key', $kebab)->sole();
        expect($widget->getKey())->toBe($firstWidgetId)
            ->and($widget->blueprint_id)->toBe($type->getKey())
            ->and($widget->name)->toBe($name)
            ->and($widget->getMetaComponent())->toBe('widgets.' . $kebab)
            ->and($widget->getAttribute('status'))->toBeTrue();
    } finally {
        app()->useAppPath($previousAppPath);
        app()->setBasePath($previousBasePath);
        new Filesystem()->deleteDirectory($directory);
    }
});

it('previews the files of a new widget without writing them, then writes the same files', function (): void {
    $directory = sys_get_temp_dir() . '/widget-maker-' . bin2hex(random_bytes(8));
    $previousAppPath = app_path();
    $previousBasePath = base_path();
    app()->useAppPath($directory . '/app');
    app()->setBasePath($directory);
    try {
        $input = new MakerInputData(
            maker: 'layout-builder.widget',
            values: ['name' => 'Maker Coverage Card', 'livewire' => true],
            dryRun: false,
            force: true,
            databaseWrites: false,
        );

        $maker = new LayoutBuilderWidgetMaker;
        $definition = $maker->definition();
        $preview = $maker->preview($input);
        $previewed = collect($preview->files->toArray())->pluck('path')->filter(static fn (mixed $path): bool => is_string($path));
        $existedBefore = $previewed->contains(static fn (string $path): bool => file_exists($path));
        $result = $maker->run($input);

        expect($definition->key)->toBe('layout-builder.widget')
            ->and($existedBefore)->toBeFalse('a preview writes nothing')
            ->and($preview->commands->first())->toContain('capell:layout-builder-make-widget')
            ->and($result->successful)->toBeTrue()
            ->and($previewed)->not->toBeEmpty()
            ->and($previewed->reject(static fn (string $path): bool => file_exists($path))->all())->toBe([])
            ->and($result->notes->first())->toContain('maker-coverage-card');
    } finally {
        app()->useAppPath($previousAppPath);
        app()->setBasePath($previousBasePath);
        new Filesystem()->deleteDirectory($directory);
    }
});

it('keeps the compatibility install action wired for consuming package setup helpers', function (): void {
    InstallPackageAction::run();

    expect(Layout::query()->where('key', LayoutEnum::Default->value)->exists())->toBeTrue()
        ->and(Widget::query()->where('key', 'page-content')->exists())->toBeTrue()
        ->and(Widget::query()->where('key', 'kitchen-sink-rich-text')->exists())->toBeFalse()
        ->and(Blueprint::query()
            ->where('type', LayoutTypeEnum::Widget->value)
            ->where('key', WidgetTypeEnum::Hero->value)
            ->exists())->toBeTrue();
});

it('builds the widget layouts relation manager table and layout tab schema', function (): void {
    $layout = Layout::factory()->create();
    $relationManager = new LayoutsRelationManager;
    $table = $relationManager->table(layoutBuilderCoverageTable());

    $tab = LayoutTab::make('layout');
    $childComponents = layoutBuilderCoverageTabComponents($tab, $layout);

    expect(LayoutsRelationManager::getTitle($layout, 'edit'))->toBe(__('capell-admin::generic.layouts'))
        ->and(array_keys($table->getColumns()))->toContain('name', 'admin.image', 'site.name', 'theme.name', 'pages_count', 'status', 'created_at', 'updated_at')
        ->and(array_keys($table->getFilters()))->toBe(['site_id'])
        ->and(collect($childComponents)->contains(static fn (mixed $component): bool => $component instanceof Livewire))->toBeTrue();
});

it('saves and removes singular relationship records through the shared form relationship action', function (): void {
    $layout = Layout::factory()->create(['name' => 'Original Layout']);
    $schema = Mockery::mock(Schema::class);
    $schema->shouldReceive('getState')->andReturn(['name' => 'Updated Layout']);

    $updateComponent = Mockery::mock(Component::class, CanEntangleWithSingularRelationships::class);
    $updateComponent->shouldReceive('getCachedExistingRecord')->andReturn($layout);
    $updateComponent->shouldReceive('hasRelationship')->andReturnTrue();
    $updateComponent->shouldReceive('getChildSchema')->andReturn($schema);
    $updateComponent->shouldReceive('mutateRelationshipDataBeforeSave')->with(['name' => 'Updated Layout'])->andReturn(['name' => 'Updated Layout']);
    $updateComponent->shouldReceive('cachedExistingRecord')->with($layout);

    SaveFormComponentRelationshipAction::run($updateComponent, new LayoutBuilderCoverageSchemaHarness);

    expect($layout->refresh()->name)->toBe('Updated Layout');

    $deleteComponent = Mockery::mock(Component::class, CanEntangleWithSingularRelationships::class);
    $deleteComponent->shouldReceive('getCachedExistingRecord')->andReturn($layout);
    $deleteComponent->shouldReceive('hasRelationship')->andReturnFalse();

    SaveFormComponentRelationshipAction::run($deleteComponent, new LayoutBuilderCoverageSchemaHarness);

    expect(Layout::query()->whereKey($layout)->exists())->toBeFalse();
});

it('adds layout builder widget assets through the repeater action workflow', function (): void {
    $assetPage = Page::factory()->create(['name' => 'Layout builder asset page']);
    $component = LayoutBuilderAssetsRepeaterHarness::make('assets');
    $component->container(Schema::make(new LayoutBuilderCoverageSchemaHarness)->operation('edit'));
    $component->generateUuidUsing(static fn (): string => 'layout-asset-row');

    $component->getAddAssetAction()->call([
        'component' => $component,
        'arguments' => [
            'asset_type' => 'page',
            'asset_id' => $assetPage->getKey(),
        ],
    ]);

    $editAction = $component->getExtraItemActions()['edit_asset'];
    $editAction
        ->schemaComponent($component)
        ->arguments(['item' => 'layout-asset-row']);

    expect($component->rawState)->toHaveKey('layout-asset-row')
        ->and($component->rawState['layout-asset-row'])->toMatchArray([
            'asset_type' => 'page',
            'asset_id' => $assetPage->getKey(),
        ])
        ->and($editAction->isVisible())->toBeTrue()
        ->and($editAction->getTooltip())->toContain('page');
});

function layoutBuilderCoverageTable(): Table
{
    $livewire = Mockery::mock(HasTable::class);
    $livewire->shouldIgnoreMissing();
    $livewire->shouldReceive('makeFilamentTranslatableContentDriver')->andReturn(null)->byDefault();
    $livewire->shouldReceive('getTableFilterState')->andReturn([])->byDefault();
    $livewire->shouldReceive('isTableLoaded')->andReturnTrue()->byDefault();
    $livewire->shouldReceive('getTableArguments')->andReturn([])->byDefault();

    return Table::make($livewire);
}

/**
 * @return array<int, mixed>
 */
function layoutBuilderCoverageTabComponents(LayoutTab $tab, Layout $layout): array
{
    $tab->container(Schema::make(new LayoutBuilderCoverageSchemaHarness)->model($layout));

    return $tab->getChildSchema()?->getComponents() ?? [];
}
