# Worked extension examples

These developer-facing recipes are kept beside the package contract. Replace the example values with the site-specific records and data objects used by the calling workflow.

<!-- example: contract Capell\LayoutBuilder\Contracts\Assets\PublicLayoutWidgetAssetsRenderer -->

```php
<?php
declare(strict_types=1);
final class ExamplePublicLayoutWidgetAssetsRendererImplementation implements \Capell\LayoutBuilder\Contracts\Assets\PublicLayoutWidgetAssetsRenderer
{
    /**
     * @param  array<string, mixed>  $widgetData
     * @param  array<string, mixed>  $options
     */
    public function render(mixed $widget, string $containerKey, array $widgetData = [], mixed $widgetAssets = null, mixed $widgetAssetsByWidget = null, array $options = []): string
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
}

app()->bind(\Capell\LayoutBuilder\Contracts\Assets\PublicLayoutWidgetAssetsRenderer::class, ExamplePublicLayoutWidgetAssetsRendererImplementation::class);
```

<!-- example: contract Capell\LayoutBuilder\Contracts\Extenders\LayoutContainerSchemaExtender -->

```php
<?php
declare(strict_types=1);
final class ExampleLayoutContainerSchemaExtenderImplementation implements \Capell\LayoutBuilder\Contracts\Extenders\LayoutContainerSchemaExtender
{
    public function themeKey(): string
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
    public function themeLabel(): string
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
    public function supports(\Capell\LayoutBuilder\Data\LayoutContainerSchemaContextData $context): bool
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
    /**
     * @return array<int, Htmlable>
     */
    public function extendContainerComponents(\Filament\Schemas\Schema $schema, \Capell\LayoutBuilder\Data\LayoutContainerSchemaContextData $context): array
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
}

app()->bind(\Capell\LayoutBuilder\Contracts\Extenders\LayoutContainerSchemaExtender::class, ExampleLayoutContainerSchemaExtenderImplementation::class);
```

<!-- example: contract Capell\LayoutBuilder\Contracts\Extenders\WidgetAssetSchemaExtender -->

```php
<?php
declare(strict_types=1);
final class ExampleWidgetAssetSchemaExtenderImplementation implements \Capell\LayoutBuilder\Contracts\Extenders\WidgetAssetSchemaExtender
{
    /**
     * @param  array<int, mixed>  $components
     * @return array<int, mixed>
     */
    public function extendAssetComponents(\Filament\Schemas\Schema $schema, array $components): array
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
    /**
     * @param  array<int, mixed>  $components
     * @return array<int, mixed>
     */
    public function extendRepeaterComponents(array $components): array
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
}

app()->bind(\Capell\LayoutBuilder\Contracts\Extenders\WidgetAssetSchemaExtender::class, ExampleWidgetAssetSchemaExtenderImplementation::class);
```

Use this when your widget's view reads its words from `meta`. The fields take the place of the title and text that every other widget has. Tag the class in your provider's `register()`.

<!-- example: contract Capell\LayoutBuilder\Contracts\Extenders\WidgetContentExtender -->

```php
<?php
declare(strict_types=1);
final class ExampleWidgetContentExtenderImplementation implements \Capell\LayoutBuilder\Contracts\Extenders\WidgetContentExtender
{
    /**
     * @return list<\Filament\Schemas\Components\Component>
     */
    public function contentComponents(\Filament\Schemas\Schema $schema, string $component): array
    {
        return $component === 'acme.opening-times'
            ? [\Filament\Forms\Components\TextInput::make('meta.heading')->label(__('acme::widgets.heading'))]
            : [];
    }
}

app()->tag([ExampleWidgetContentExtenderImplementation::class], \Capell\LayoutBuilder\Contracts\Extenders\WidgetContentExtender::TAG);
```

Give the fields in the order of the page, and leave at most six in sight. The rest goes in a part that is closed at first and says in one line what it holds:

- `WidgetPart::look(...)` for how the widget is drawn: its style, its colours, a small line that only belongs to a style. It stands in the whole form, not in the visual editor's panel.
- `WidgetPart::group($name, $fields, $when)` for a part that only some styles or pages use. It is there while `$when` is true, or while it holds something that somebody typed. `WidgetPart::belowHomePage()` is such a condition, for a link to the page above.
- `WidgetPart::onlyWhen($field, $when)` for one field, by the same rule.
- `WidgetPicture::make($upload, description: [...], more: [...], address: 'meta.image')` for a picture.

A widget that uses `WidgetPart` has a field for all that it draws, so the panel leaves out the general picture and buttons unless they hold something. Does its view draw the general picture? Then add `WidgetPart::drawsGeneralPicture()`. Check your form in a test with the visual editor open on it: `expect(WidgetFormRules::broken($editor->instance()))->toBe([]);`.

<!-- example: contract Capell\LayoutBuilder\Contracts\Extenders\WidgetSchemaExtender -->

```php
<?php
declare(strict_types=1);
final class ExampleWidgetSchemaExtenderImplementation implements \Capell\LayoutBuilder\Contracts\Extenders\WidgetSchemaExtender
{
    /**
     * @param  array<int, mixed>  $components
     * @return array<int, mixed>
     */
    public function extendDisplayComponents(\Filament\Schemas\Schema $schema, array $components): array
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
}

app()->bind(\Capell\LayoutBuilder\Contracts\Extenders\WidgetSchemaExtender::class, ExampleWidgetSchemaExtenderImplementation::class);
```

<!-- example: contract Capell\LayoutBuilder\Contracts\LayoutContainerThemePresentationProjector -->

```php
<?php
declare(strict_types=1);
final class ExampleLayoutContainerThemePresentationProjectorImplementation implements \Capell\LayoutBuilder\Contracts\LayoutContainerThemePresentationProjector
{
    public function themeKey(): string
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
    /**
     * @param  array<string, mixed>  $state
     */
    public function project(array $state): \Capell\LayoutBuilder\Data\LayoutContainerThemePresentationData
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
}

app()->bind(\Capell\LayoutBuilder\Contracts\LayoutContainerThemePresentationProjector::class, ExampleLayoutContainerThemePresentationProjectorImplementation::class);
```

<!-- example: contract Capell\LayoutBuilder\Contracts\LayoutContentGroupContributor -->

```php
<?php
declare(strict_types=1);
final class ExampleLayoutContentGroupContributorImplementation implements \Capell\LayoutBuilder\Contracts\LayoutContentGroupContributor
{
    public function priority(): int
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
    public function group(\Capell\LayoutBuilder\Data\LayoutContentGroupData $group, \Capell\LayoutBuilder\Data\LayoutContentInventoryContextData $context): \Capell\LayoutBuilder\Data\LayoutContentGroupData
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
    public function item(\Capell\LayoutBuilder\Data\LayoutContentItemData $item, \Capell\LayoutBuilder\Data\LayoutContentInventoryContextData $context): \Capell\LayoutBuilder\Data\LayoutContentItemData
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
    /**
     * @return array<int, string>
     */
    public function eagerLoads(): array
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
    /**
     * @return array<int, string>
     */
    public function cacheDependencies(): array
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
}

app()->bind(\Capell\LayoutBuilder\Contracts\LayoutContentGroupContributor::class, ExampleLayoutContentGroupContributorImplementation::class);
```

<!-- example: contract Capell\LayoutBuilder\Contracts\LayoutSidebarWidgetContributor -->

```php
<?php
declare(strict_types=1);
final class ExampleLayoutSidebarWidgetContributorImplementation implements \Capell\LayoutBuilder\Contracts\LayoutSidebarWidgetContributor
{
    /**
     * @return array<int, LayoutSidebarWidgetData>
     */
    public function sidebarWidgets(): array
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
}

app()->bind(\Capell\LayoutBuilder\Contracts\LayoutSidebarWidgetContributor::class, ExampleLayoutSidebarWidgetContributorImplementation::class);
```

Leave out a widget that has nothing to show on this page, wrapper included. The check runs before public Blade renders, so it may query. Return false only when the widget would otherwise render empty.

<!-- example: contract Capell\LayoutBuilder\Contracts\PublicLayoutWidgetAvailability -->

```php
<?php
declare(strict_types=1);
final class ExampleOpeningTimesWidgetAvailability implements \Capell\LayoutBuilder\Contracts\PublicLayoutWidgetAvailability
{
    public function available(\Capell\LayoutBuilder\Models\Widget $widget, \Capell\Frontend\Data\FrontendRenderContextData $context): bool
    {
        if ($widget->getMetaComponent() !== 'acme-opening-times::widget') {
            return true;
        }

        return $context->site !== null && \Acme\OpeningTimes\Models\OpeningTime::query()
            ->where('site_id', $context->site->id)
            ->exists();
    }
}

app()->tag([ExampleOpeningTimesWidgetAvailability::class], \Capell\LayoutBuilder\Contracts\PublicLayoutWidgetAvailability::TAG);
```

<!-- example: contract Capell\LayoutBuilder\Contracts\PublicLayoutWidgetPayloadContributor -->

```php
<?php
declare(strict_types=1);
final class ExamplePublicLayoutWidgetPayloadContributorImplementation implements \Capell\LayoutBuilder\Contracts\PublicLayoutWidgetPayloadContributor
{
    public function priority(): int
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
    /**
     * @return array<string, mixed>
     */
    public function data(\Capell\LayoutBuilder\Models\Widget $widget, \Capell\Core\Models\Page $page, \Capell\Core\Models\Language $language, string $containerKey, int $occurrence): array
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
    public function html(\Capell\LayoutBuilder\Models\Widget $widget, \Capell\Core\Models\Page $page, \Capell\Core\Models\Language $language, string $containerKey, int $occurrence): ?string
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
}

app()->bind(\Capell\LayoutBuilder\Contracts\PublicLayoutWidgetPayloadContributor::class, ExamplePublicLayoutWidgetPayloadContributorImplementation::class);
```

<!-- example: contract Capell\LayoutBuilder\Contracts\PublicLayoutWidgetPayloadResolver -->

```php
<?php
declare(strict_types=1);
final class ExamplePublicLayoutWidgetPayloadResolverImplementation implements \Capell\LayoutBuilder\Contracts\PublicLayoutWidgetPayloadResolver
{
    /**
     * @return array<string, mixed>
     */
    public function data(\Capell\LayoutBuilder\Models\Widget $widget, \Capell\Core\Models\Page $page, \Capell\Core\Models\Language $language, string $containerKey, int $occurrence): array
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
    public function html(\Capell\LayoutBuilder\Models\Widget $widget, \Capell\Core\Models\Page $page, \Capell\Core\Models\Language $language, string $containerKey, int $occurrence): ?string
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
}

app()->bind(\Capell\LayoutBuilder\Contracts\PublicLayoutWidgetPayloadResolver::class, ExamplePublicLayoutWidgetPayloadResolverImplementation::class);
```

For a theme that writes CSS of its own from the colours of the visual editor's Theme panel. The editor asks it for that CSS while somebody chooses a colour, so the page on the canvas looks as it will after **Save theme**. A theme that only reads the `--theme-*` variables needs none of this.

<!-- example: contract Capell\LayoutBuilder\Contracts\ThemePreviewCssContributor -->

```php
<?php
declare(strict_types=1);
final class ExampleThemePreviewCssContributor implements \Capell\LayoutBuilder\Contracts\ThemePreviewCssContributor
{
    /**
     * @param  array<string, string>  $values  what a save would store for this theme, such as ['accentColor' => '#aa3311']
     */
    public function themePreviewCss(\Capell\Core\Models\Theme $theme, ?\Capell\Core\Models\Site $site, array $values): string
    {
        if ($theme->key !== 'example-theme' || ! isset($values['accentColor'])) {
            return '';
        }

        return ':root { --example-button: ' . $values['accentColor'] . '; }';
    }
}

app()->tag(ExampleThemePreviewCssContributor::class, \Capell\LayoutBuilder\Contracts\ThemePreviewCssContributor::TAG);
```

<!-- example: contract Capell\LayoutBuilder\Contracts\WidgetAssetReferenceRepointer -->

```php
<?php
declare(strict_types=1);
final class ExampleWidgetAssetReferenceRepointerImplementation implements \Capell\LayoutBuilder\Contracts\WidgetAssetReferenceRepointer
{
    public function repoint(\Illuminate\Database\Eloquent\Model $asset, int|string $fromAssetId, int|string $toAssetId): int
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
}

app()->bind(\Capell\LayoutBuilder\Contracts\WidgetAssetReferenceRepointer::class, ExampleWidgetAssetReferenceRepointerImplementation::class);
```

<!-- example: contract Capell\LayoutBuilder\Contracts\WidgetExtensions\WidgetExtensionBatchPayloadResolver -->

```php
<?php
declare(strict_types=1);
final class ExampleWidgetExtensionBatchPayloadResolverImplementation implements \Capell\LayoutBuilder\Contracts\WidgetExtensions\WidgetExtensionBatchPayloadResolver
{
    /**
     * Resolve public payloads for a batch keyed by opaque widget instance ID.
     *
     * @return array<string, Data>
     */
    public function resolve(\Capell\LayoutBuilder\Data\WidgetExtensions\WidgetExtensionPayloadBatchData $batch): array
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
}

app()->bind(\Capell\LayoutBuilder\Contracts\WidgetExtensions\WidgetExtensionBatchPayloadResolver::class, ExampleWidgetExtensionBatchPayloadResolverImplementation::class);
```

<!-- example: contract Capell\LayoutBuilder\Contracts\WidgetExtensions\WidgetExtensionDependencyResolver -->

```php
<?php
declare(strict_types=1);
final class ExampleWidgetExtensionDependencyResolverImplementation implements \Capell\LayoutBuilder\Contracts\WidgetExtensions\WidgetExtensionDependencyResolver
{
    /**
     * Resolve stable content-graph dependency identifiers such as `media:123`.
     *
     * @return list<string>
     */
    public function resolve(\Spatie\LaravelData\Data $input): array
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
}

app()->bind(\Capell\LayoutBuilder\Contracts\WidgetExtensions\WidgetExtensionDependencyResolver::class, ExampleWidgetExtensionDependencyResolverImplementation::class);
```

<!-- example: contract Capell\LayoutBuilder\Contracts\WidgetExtensions\WidgetExtensionStateUpcaster -->

```php
<?php
declare(strict_types=1);
final class ExampleWidgetExtensionStateUpcasterImplementation implements \Capell\LayoutBuilder\Contracts\WidgetExtensions\WidgetExtensionStateUpcaster
{
    /**
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    public function upcast(array $state, int $fromVersion, int $toVersion): array
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
}

app()->bind(\Capell\LayoutBuilder\Contracts\WidgetExtensions\WidgetExtensionStateUpcaster::class, ExampleWidgetExtensionStateUpcasterImplementation::class);
```

<!-- example: contract Capell\LayoutBuilder\Contracts\WidgetSnapshots\WidgetSnapshotLocatorCipher -->

```php
<?php
declare(strict_types=1);
final class ExampleWidgetSnapshotLocatorCipherImplementation implements \Capell\LayoutBuilder\Contracts\WidgetSnapshots\WidgetSnapshotLocatorCipher
{
    public function encrypt(string $plaintext): string
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
    public function decrypt(string $ciphertext): string
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
}

app()->bind(\Capell\LayoutBuilder\Contracts\WidgetSnapshots\WidgetSnapshotLocatorCipher::class, ExampleWidgetSnapshotLocatorCipherImplementation::class);
```

<!-- example: action install -->

```php
<?php
declare(strict_types=1);
$inputs = []; // Supply the arguments required by the action handle() method.
resolve(\Capell\LayoutBuilder\Actions\InstallLayoutBuilderPackageAction::class)->handle(...$inputs);
```

<!-- example: action pruneLayoutBulkChangeRuns -->

```php
<?php
declare(strict_types=1);
$inputs = []; // Supply the arguments required by the action handle() method.
resolve(\Capell\LayoutBuilder\Actions\PruneLayoutBulkChangeRunsAction::class)->handle(...$inputs);
```

<!-- example: action setup -->

```php
<?php
declare(strict_types=1);
$inputs = []; // Supply the arguments required by the action handle() method.
resolve(\Capell\LayoutBuilder\Actions\SetupLayoutBuilderPackageAction::class)->handle(...$inputs);
```

## PublicLayoutAssetMembership adapter

This adapter delegates to the shipped implementation so the existing eligibility,
ownership or pagination bounds remain in force. Resolve the backend by its concrete
class to avoid resolving the replacement contract recursively.

<!-- example: contract Capell\LayoutBuilder\Contracts\PublicLayoutAssetMembership -->

```php
<?php
declare(strict_types=1);

final class ExamplePublicLayoutAssetMembershipAdapter implements \Capell\LayoutBuilder\Contracts\PublicLayoutAssetMembership
{
    public function __construct(private readonly \Capell\LayoutBuilder\Support\Assets\LayoutBuilderPublicLayoutAssetMembership $backend) {}

    #[\Override]
    public function contains(\Illuminate\Database\Eloquent\Model $asset, \Capell\Core\Models\Page $page, \Capell\Core\Models\Layout $layout, \Capell\Core\Models\Language $language): bool
    {
        return $this->backend->contains($asset, $page, $layout, $language);
    }
}

app()->bind(\Capell\LayoutBuilder\Contracts\PublicLayoutAssetMembership::class, ExamplePublicLayoutAssetMembershipAdapter::class);
```

<!-- example: contract Capell\LayoutBuilder\Contracts\LayoutEditorState -->

```php
<?php
declare(strict_types=1);
final class ExampleLayoutEditorState implements \Capell\LayoutBuilder\Contracts\LayoutEditorState
{
    /**
     * @param  array<string, array<string, mixed>>|null  $containers
     */
    public function __construct(public \Capell\Core\Models\Layout $layout, public ?array $containers = null)
    {
        $this->containers ??= [];
    }

    public function getSite(): ?\Capell\Core\Models\Site
    {
        return $this->layout->site;
    }
}

app()->bind(\Capell\LayoutBuilder\Contracts\LayoutEditorState::class, ExampleLayoutEditorState::class);
```

<!-- example: action sanitizeBlockHtml -->

```php
<?php

declare(strict_types=1);

use Capell\BlockLibrary\Actions\SanitizeBlockHtmlAction;

$safeHtml = SanitizeBlockHtmlAction::run('<p onclick="alert(1)">Opening hours</p>');
```

## Widgets that show the page's own text

If your widget's view prints the text of the page it stands on, such as `$page->translation->content`, name its component in your provider's `boot()`:

```php
use Capell\LayoutBuilder\Support\PublicPageText\PageTextWidgetRegistry;

resolve(PageTextWidgetRegistry::class)->register('acme.article-body');
```

Site search, feeds, `llms.txt`, Markdown copies, the headless API and the automatic description hold a page's own text only while a visible widget shows it. Capell cannot read that from a view, so a widget you do not name counts as showing something else, and the text of its pages is missing there. A view you register for `capell.widget.page.content`, and a component of your own on the widget with the key `page-content`, need nothing.

## Where a widget opens

A click on a widget in the visual editor opens the panel, or the whole form full screen when the widget has a list or more than five fields of its own. If the widgets of a type you ship should always open in one of them, set `opens_in` in the type's admin settings:

```php
use Capell\LayoutBuilder\Enums\WidgetOpeningEnum;
use Capell\LayoutBuilder\Support\WidgetOpening;

$blueprint->admin = [...$blueprint->admin, WidgetOpening::ADMIN_KEY => WidgetOpeningEnum::Panel->value];
```

An administrator can change it with **Opens in** on the widget's type.

## What stands beside the page

The panel holds what people change often: the words, the main picture, the buttons, and the rows or items. How a widget is drawn, its name and key, its dates and the developer options stand in the whole form only. The panel counts the settings that were changed there and leads to them.

If one choice makes your widget what it is, such as the menu that a navigation shows, mark its field so it stands beside the page too:

```php
use Capell\LayoutBuilder\Support\ContentRights\WidgetContentFields;

Select::make('navigation_id')->meta(WidgetContentFields::MAIN_CHOICE, true);
```
