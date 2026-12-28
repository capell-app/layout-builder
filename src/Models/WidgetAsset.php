<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Models;

use Capell\Core\Concerns\HasCapellMedia;
use Capell\Core\Concerns\HasCapellTable;
use Capell\Core\Contracts\Media\ShownThroughRecords;
use Capell\Core\Data\Database\SqlFragment;
use Capell\Core\Enums\Database\DatabaseFamily;
use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Facades\CapellDatabase;
use Capell\Core\Models\Concerns\ComposhipsJsonRelationshipsTrait;
use Capell\Core\Models\Concerns\HasAssets;
use Capell\Core\Models\Concerns\HasMetaData;
use Capell\Core\Models\Concerns\HasUserstamps;
use Capell\Core\Models\Contracts\Userstampable;
use Capell\Core\Models\Language;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Database\Relations\BelongsToByTextKey;
use Capell\LayoutBuilder\Database\Factories\WidgetAssetFactory;
use Capell\LayoutBuilder\Support\EditorDraft\EditorDraftWorld;
use Capell\LayoutBuilder\Support\PageItemsLock;
use Capell\LayoutBuilder\Support\ParkedWidgetItems;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Expression;
use Override;
use Spatie\MediaLibrary\HasMedia;

/**
 * @property int|null $widget_id
 */
class WidgetAsset extends Model implements HasMedia, ShownThroughRecords, Userstampable
{
    use ComposhipsJsonRelationshipsTrait {
        newBelongsTo as private newBelongsToByAnyKey;
    }
    use HasAssets;
    use HasCapellMedia;
    use HasCapellTable;

    /** @use HasFactory<WidgetAssetFactory> */
    use HasFactory;

    use HasMetaData;
    use HasUserstamps;

    protected $table = 'widget_assets';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'container',
        'workspace_id',
        'pageable_type',
        'pageable_id',
        'meta',
        'occurrence',
        'order',
        'asset_id',
        'asset_type',
        'widget_id',
    ];

    protected static string $factory = WidgetAssetFactory::class;

    /** @param  array<string, mixed>  $options */
    #[Override]
    public function save(array $options = []): bool
    {
        return $this->exists && ! $this->isDirty() ? parent::save($options) : PageItemsLock::forItem($this, fn (): bool => parent::save($options));
    }

    #[Override]
    public function delete(): ?bool
    {
        return PageItemsLock::forItem($this, fn (): ?bool => parent::delete(), isRemoved: true);
    }

    #[Override]
    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(MediaCollectionEnum::Image->value)->singleFile();
        $this->addMediaCollection('hero_video_desktop')->singleFile();
        $this->addMediaCollection('hero_video_tablet')->singleFile();
        $this->addMediaCollection('hero_video_mobile')->singleFile();
        $this->addMediaCollection('hero_image_desktop')->singleFile();
        $this->addMediaCollection('hero_image_tablet')->singleFile();
        $this->addMediaCollection('hero_image_mobile')->singleFile();
    }

    /**
     * @return BelongsTo<Widget, $this>
     */
    public function widget(): BelongsTo
    {
        return $this->belongsTo(Widget::class, 'widget_id');
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function pageable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * The page or layout the item is placed on. An item without a page is part of the widget wherever that is used.
     * What is changed in the page's draft shows nowhere yet: whoever publishes the draft is asked.
     *
     * @return list<Model>
     */
    #[Override]
    public function recordsShowingIt(): array
    {
        if (resolve(EditorDraftWorld::class)->isOpen()) {
            return [];
        }

        $type = $this->getAttribute('pageable_type');
        $class = is_string($type) && $type !== '' ? (Relation::getMorphedModel($type) ?? $type) : null;
        $shownOn = $class !== null && is_a($class, Model::class, true)
            ? (new $class)->newQueryWithoutScopes()->find($this->getAttribute('pageable_id'))
            : (new Widget)->newQueryWithoutScopes()->find($this->widget_id);

        return $shownOn instanceof Model ? [$shownOn] : [];
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function asset(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function linkedPage(): MorphTo
    {
        return $this->morphTo('meta->linked_pageable_type', 'meta->linked_pageable_id');
    }

    /**
     * Laravel asks whether the asset exists through a BelongsTo built here, and asset_id is text.
     *
     * @template TRelatedModel of Model
     * @template TDeclaringModel of Model
     *
     * @param  Builder<TRelatedModel>  $query
     * @param  TDeclaringModel  $child
     * @param  array<array-key, string>|string  $foreignKey
     * @param  array<array-key, string>|string|null  $ownerKey
     * @param  string  $relation
     * @return BelongsTo<TRelatedModel, TDeclaringModel>
     */
    #[Override]
    protected function newBelongsTo(Builder $query, Model $child, $foreignKey, $ownerKey, $relation): BelongsTo
    {
        return $foreignKey === 'asset_id' && is_string($ownerKey)
            ? new BelongsToByTextKey($query, $child, $foreignKey, $ownerKey, $relation)
            : $this->newBelongsToByAnyKey($query, $child, $foreignKey, $ownerKey, $relation);
    }

    protected function getWidgetIdAttribute(): ?int
    {
        $value = $this->attributes['widget_id'] ?? null;

        return is_numeric($value) ? (int) $value : null;
    }

    protected function setWidgetIdAttribute(mixed $value): void
    {
        $this->attributes['widget_id'] = $value;
    }

    protected function getAssetKeyAttribute(): string
    {
        return $this->asset_type . '.' . $this->asset_id;
    }

    /**
     * @param  Builder<Model>  $query
     * @param  'asc'|'desc'  $dir
     */
    protected function scopeOrdered(Builder $query, string $dir = 'asc'): void
    {
        $query->orderBy($this->qualifyColumn('order'), $dir);
    }

    /**
     * Leaves out the items kept aside after their widget was removed. No page shows them.
     *
     * @param  Builder<Model>  $query
     */
    protected function scopeInUse(Builder $query): void
    {
        $query->where($this->qualifyColumn('occurrence'), '<', ParkedWidgetItems::FIRST_POSITION);
    }

    /**
     * @param  Builder<Model>  $query
     * @param  'asc'|'desc'  $direction
     */
    protected function scopeAlphabetical(Builder $query, Language $language, string $direction = 'asc'): void
    {
        $query->orderBy(
            Translation::query()->select('title')
                ->where('translatable_id', '=', $this->assetKeyAsNumber($query))
                ->whereColumn('translatable_type', $this->qualifyColumn('asset_type'))
                ->where('language_id', $language->id),
            $direction,
        );
    }

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'meta' => 'json',
            'workspace_id' => 'integer',
            'order' => 'integer',
            'occurrence' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
            'deleted_at' => 'immutable_datetime',
        ];
    }

    /**
     * The stored key for comparing with a numeric one. PostgreSQL compares no text with a number, and turning the
     * number into text instead would leave its index unused: every public page sorts its items by title.
     *
     * @param  Builder<Model>  $query
     * @return Expression<literal-string>
     */
    private function assetKeyAsNumber(Builder $query): Expression
    {
        $column = $query->getQuery()->getGrammar()->wrap($this->qualifyColumn('asset_id'));

        return SqlFragment::raw(CapellDatabase::for($query->getModel())->family() === DatabaseFamily::PostgreSql
            ? sprintf('CASE WHEN %1$s ~ \'^[0-9]{1,18}$\' THEN CAST(%1$s AS BIGINT) END', $column)
            : $column)->expression();
    }
}
