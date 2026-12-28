<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Models;

use BackedEnum;
use Bkwld\Cloner\Cloneable;
use Capell\Core\Actions\ResolveRenderableComponentAction;
use Capell\Core\Concerns\HasCapellMedia;
use Capell\Core\Concerns\HasCapellTable;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Contracts\Publishing\SchedulesPublication;
use Capell\Core\Data\Database\SqlFragment;
use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Facades\CapellDatabase;
use Capell\Core\Models\Blueprint as CoreBlueprint;
use Capell\Core\Models\Concerns\HasBlueprint;
use Capell\Core\Models\Concerns\HasMetaData;
use Capell\Core\Models\Concerns\HasPublishDates;
use Capell\Core\Models\Concerns\HasStatus;
use Capell\Core\Models\Concerns\HasTranslations;
use Capell\Core\Models\Concerns\HasUserstamps;
use Capell\Core\Models\Contracts\Blueprintable;
use Capell\Core\Models\Contracts\Publishable;
use Capell\Core\Models\Contracts\Statusable;
use Capell\Core\Models\Contracts\Translatable;
use Capell\Core\Models\Contracts\Userstampable;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Support\Activity\ActivityLogCompat;
use Capell\Core\Support\Activity\LogOptions;
use Capell\Core\Support\Activity\LogsActivity;
use Capell\Core\Support\TableName;
use Capell\LayoutBuilder\Actions\AnnouncePageTextChangeAction;
use Capell\LayoutBuilder\Database\Factories\WidgetFactory;
use Capell\LayoutBuilder\Support\Widgets\SampleWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Override;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Staudenmeir\EloquentHasManyDeep\HasRelationships;

/**
 * @property array<string, mixed>|null $admin
 * @property int $layouts_count
 * @property-read Collection<int, Media> $media
 */
class Widget extends Model implements Blueprintable, HasMedia, Publishable, SchedulesPublication, Statusable, Translatable, Userstampable
{
    use Cloneable;
    use HasBlueprint;
    use HasCapellMedia;
    use HasCapellTable;

    /** @use HasFactory<WidgetFactory> */
    use HasFactory;

    use HasMetaData;
    use HasPublishDates;
    use HasRelationships;

    /** @use HasStatus<self> */
    use HasStatus;

    use HasTranslations;
    use HasUserstamps;
    use LogsActivity;
    use SoftDeletes;

    protected $table = 'widgets';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'admin',
        'component',
        'component_item',
        'is_livewire',
        'key',
        'meta',
        'name',
        'visible_from',
        'visible_until',
        'status',
        'blueprint_id',
        'view_file',
    ];

    protected static string $factory = WidgetFactory::class;

    /**
     * @var array|string[]
     */
    protected array $cloneable_relations = [
        'translations',
        'assets',
    ];

    private bool $isMissingPlaceholder = false;

    /**
     * An unsaved stand-in for a layout entry whose widget was deleted or whose package was
     * removed. It keeps editor indexes aligned so the entry can be removed or replaced.
     */
    public static function missingPlaceholder(string $key): self
    {
        $widget = new self;
        $widget->setRawAttributes(['key' => $key, 'status' => false]);
        $widget->setRelation('assets', new Collection);
        $widget->setRelation('blueprint', null);
        $widget->isMissingPlaceholder = true;

        return $widget;
    }

    public function isMissingPlaceholder(): bool
    {
        return $this->isMissingPlaceholder && ! $this->exists;
    }

    /**
     * Copies of a page's text are told first and separately: they are kept by page and never record
     * this widget, so clearing what does record it would leave them as they were.
     *
     * @return list<string>
     */
    #[Override]
    public function scheduledPublicationSurrogateKeys(): array
    {
        return AnnouncePageTextChangeAction::run([$this->key]);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return ActivityLogCompat::options('widget', ['updated_at', 'created_at', 'deleted_at']);
    }

    #[Override]
    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(MediaCollectionEnum::Image->value)->singleFile();
        $this->addMediaCollection(MediaCollectionEnum::BackgroundImage->value)->singleFile();
        $this->addMediaCollection('hero_video_desktop')->singleFile();
        $this->addMediaCollection('hero_video_tablet')->singleFile();
        $this->addMediaCollection('hero_video_mobile')->singleFile();
        $this->addMediaCollection('hero_image_desktop')->singleFile();
        $this->addMediaCollection('hero_image_tablet')->singleFile();
        $this->addMediaCollection('hero_image_mobile')->singleFile();
    }

    /** @return BelongsTo<CoreBlueprint, $this> */
    #[Override]
    public function blueprint(): BelongsTo
    {
        return $this->belongsTo(CoreBlueprint::class, 'blueprint_id');
    }

    public function getMetaComponentType(): string
    {
        if ($this->is_livewire !== null) {
            return $this->is_livewire ? 'livewire' : 'blade';
        }

        if (array_key_exists('livewire', $this->meta ?? [])) {
            return $this->meta['livewire'] === true ? 'livewire' : 'blade';
        }

        $blueprint = $this->relationLoaded('blueprint')
            ? $this->getRelation('blueprint')
            : null;

        if ($blueprint instanceof CoreBlueprint && $blueprint->is_livewire !== null) {
            return $blueprint->is_livewire ? 'livewire' : 'blade';
        }

        if ($blueprint instanceof CoreBlueprint && array_key_exists('livewire', $blueprint->meta ?? [])) {
            return $blueprint->meta['livewire'] === true ? 'livewire' : 'blade';
        }

        return 'blade';
    }

    /**
     * Null when the widget's renderable cannot be resolved. Every public layout view skips such a widget, so
     * one unregistered component cannot take the rest of the page down; the reason goes to the log only.
     */
    public function getComponent(): ?string
    {
        try {
            return ResolveRenderableComponentAction::run(
                'layout-widget',
                $this->getMetaComponent() ?? config('capell-layout-builder.default_widget', 'capell.widget.default'),
                $this->getMetaComponentType(),
            );
        } catch (InvalidArgumentException $invalidArgumentException) {
            $this->logUnrenderableComponent($invalidArgumentException);

            return null;
        }
    }

    public function getMetaComponent(): ?string
    {
        $blueprint = $this->loadedBlueprint();
        $meta = $this->componentMetadata($this->getAttribute('meta'));
        $blueprintMeta = $this->componentMetadata($blueprint?->getAttribute('meta'));

        $value = $this->component
            ?? $meta['component']
            ?? ($blueprint instanceof CoreBlueprint ? $blueprint->component : null)
            ?? $blueprintMeta['component'];

        return $this->nullableComponentString($value);
    }

    public function getComponentItem(): ?string
    {
        $blueprint = $this->loadedBlueprint();
        $meta = $this->componentMetadata($this->getAttribute('meta'));
        $blueprintMeta = $this->componentMetadata($blueprint?->getAttribute('meta'));

        $value = $this->component_item
            ?? $meta['component_item']
            ?? ($blueprint instanceof CoreBlueprint ? $blueprint->component_item : null)
            ?? $blueprintMeta['component_item'];

        return $this->nullableComponentString($value);
    }

    public function getViewFile(): ?string
    {
        $blueprint = $this->loadedBlueprint();
        $meta = $this->componentMetadata($this->getAttribute('meta'));
        $blueprintMeta = $this->componentMetadata($blueprint?->getAttribute('meta'));

        $value = $this->view_file
            ?? $meta['view_file']
            ?? ($blueprint instanceof CoreBlueprint ? $blueprint->view_file : null)
            ?? $blueprintMeta['view_file'];

        return $this->nullableComponentString($value);
    }

    /** @return MorphOne<Media, $this> */
    public function image(): MorphOne
    {
        return $this->morphOneMedia(MediaCollectionEnum::Image->value);
    }

    /** @return MorphOne<Media, $this> */
    public function backgroundImage(): MorphOne
    {
        return $this->morphOneMedia(MediaCollectionEnum::BackgroundImage->value);
    }

    /**
     * Fills both picture relations from the loaded media. Every picture has the type "image", so only its collection
     * tells a background from a picture that stands beside the words.
     */
    public function setPicturesFromLoadedMedia(): void
    {
        $background = MediaCollectionEnum::BackgroundImage->value;
        $pictures = $this->media->where('type', MediaCollectionEnum::Image->value);

        $this->setRelation('image', $pictures->firstWhere('collection_name', '!=', $background));
        $this->setRelation('backgroundImage', $pictures->firstWhere('collection_name', $background));
    }

    /** @return HasMany<WidgetAsset, $this> */
    public function assets(): HasMany
    {
        return $this->hasMany(WidgetAsset::class, 'widget_id')
            ->chaperone();
    }

    /** @return HasMany<WidgetAsset, $this> */
    public function layoutWidgetAssets(): HasMany
    {
        return $this->assets()
            ->whereNull('pageable_type')
            ->whereNull('pageable_id');
    }

    /** @return HasMany<WidgetAsset, $this> */
    public function widgetAssets(): HasMany
    {
        return $this->layoutWidgetAssets();
    }

    /** @return HasMany<WidgetAsset, $this> */
    public function widgetPageAssets(): HasMany
    {
        return $this->assets()
            ->whereNotNull('pageable_type')
            ->whereNotNull('pageable_id');
    }

    /** @return HasMany<WidgetWidget, $this> */
    public function widgets(): HasMany
    {
        return $this->hasMany(WidgetWidget::class)
            ->ordered()
            ->chaperone();
    }

    /** @return HasMany<WidgetAsset, $this> */
    public function pageAssets(Pageable $page, string $container, int $occurrence): HasMany
    {
        return $this->assets()
            ->where(TableName::resolve('widget_assets') . '.pageable_type', $page->getMorphClass())
            ->where(TableName::resolve('widget_assets') . '.pageable_id', $page->getKey())
            ->where(TableName::resolve('widget_assets') . '.container', $container)
            ->where(TableName::resolve('widget_assets') . '.occurrence', $occurrence);
    }

    /**
     * @return MorphToMany<Page, $this>
     */
    public function pages(): MorphToMany
    {
        return $this->morphedByMany(
            Page::class,
            'asset',
            TableName::resolve('widget_assets'),
            'widget_id',
            'asset_id',
        );
    }

    #[Override]
    protected static function booted(): void
    {
        // The event carries the copy, not the widget that is copied.
        static::replicating(SampleWidget::forget(...));
    }

    /**
     * @param  Builder<Model>  $query
     * @param  Builder<Layout>|null  $layoutsQuery
     */
    protected function scopeWithLayoutsCount(Builder $query, ?Builder $layoutsQuery = null): void
    {
        if ($query->getQuery()->columns === null) {
            $query->select($this->qualifyColumn('*'));
        }

        $layoutsQuery ??= Layout::query();
        $layoutsQuery = (clone $layoutsQuery)->select($layoutsQuery->qualifyColumn('containers'));
        $grammar = $query->getQuery()->getGrammar();
        $matchesWidgetKey = CapellDatabase::for($query->getModel())->queryDialect()->jsonExactSearch(
            SqlFragment::raw($grammar->wrap('layout_usage.containers')),
            SqlFragment::raw($grammar->wrap(TableName::resolve('widgets') . '.key')),
            '$.*.widgets[*].widget_key',
        );

        $layoutsCountQuery = $query->getQuery()->newQuery()
            ->fromSub($layoutsQuery, 'layout_usage')
            ->selectRaw('COUNT(*)');
        $matchesWidgetKey->applyWhere($layoutsCountQuery);

        $query->selectSub($layoutsCountQuery, 'layouts_count');
    }

    /**
     * @param  Builder<Model>  $query
     * @param  'asc'|'desc'  $dir
     */
    protected function scopeOrdered(Builder $query, string $dir = 'asc'): void
    {
        $query->orderBy($this->qualifyColumn('order'), $dir)
            ->orderBy($this->qualifyColumn('name'), $dir);
    }

    protected function getTypeIdAttribute(): ?int
    {
        $value = $this->attributes['blueprint_id'] ?? null;

        return is_numeric($value) ? (int) $value : null;
    }

    protected function setTypeIdAttribute(mixed $value): void
    {
        $this->attributes['blueprint_id'] = $value;
    }

    protected function getBlueprintIdAttribute(): ?int
    {
        return $this->getTypeIdAttribute();
    }

    protected function setBlueprintIdAttribute(mixed $value): void
    {
        $this->attributes['blueprint_id'] = $value;
    }

    protected function setMetaAttribute(mixed $value): void
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        if (! is_array($value)) {
            $this->attributes['meta'] = $value === null ? null : json_encode($value);

            return;
        }

        foreach (['component', 'component_item', 'view_file'] as $column) {
            if (array_key_exists($column, $value)) {
                $this->attributes[$column] = $this->nullableComponentString($value[$column]);
                unset($value[$column]);
            }
        }

        if (array_key_exists('livewire', $value)) {
            $this->attributes['is_livewire'] = (bool) $value['livewire'];
            unset($value['livewire']);
        }

        $this->attributes['meta'] = $value === [] ? null : json_encode($value);
    }

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'admin' => 'json',
            'is_livewire' => 'boolean',
            'meta' => 'json',
            'visible_from' => 'datetime',
            'visible_until' => 'datetime',
            'status' => 'boolean',
        ];
    }

    private function logUnrenderableComponent(InvalidArgumentException $reason): void
    {
        // The loader and the views each ask, so warn once per widget per request or job.
        $context = 'capell-layout-builder.unrenderable-widget.' . $this->id;

        if (Context::hasHidden($context)) {
            return;
        }

        Context::addHidden($context, true);

        Log::warning('Skipped a layout widget that cannot be rendered.', [
            'widget_id' => $this->id,
            'widget_key' => $this->key,
            'reason' => $reason->getMessage(),
        ]);
    }

    private function loadedBlueprint(): ?CoreBlueprint
    {
        $blueprint = $this->relationLoaded('blueprint')
            ? $this->getRelation('blueprint')
            : null;

        return $blueprint instanceof CoreBlueprint ? $blueprint : null;
    }

    /**
     * @return array{component: mixed, component_item: mixed, view_file: mixed}
     */
    private function componentMetadata(mixed $metadata): array
    {
        if (! is_array($metadata)) {
            $metadata = [];
        }

        return [
            'component' => $metadata['component'] ?? null,
            'component_item' => $metadata['component_item'] ?? null,
            'view_file' => $metadata['view_file'] ?? null,
        ];
    }

    private function nullableComponentString(mixed $value): ?string
    {
        if ($value instanceof BackedEnum) {
            $value = $value->value;
        }

        if (! is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
