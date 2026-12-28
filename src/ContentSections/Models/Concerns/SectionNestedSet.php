<?php

declare(strict_types=1);

namespace Capell\ContentSections\Models\Concerns;

use Aimeos\Nestedset\QueryBuilder;
use Capell\ContentSections\Models\Section;
use Capell\Core\Support\PageTree\PageTreeLock;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Query\Builder as BaseBuilder;
use LogicException;

/**
 * Keeps the section tree right when several people change sections at once. `parent_id` says where a section belongs;
 * the tree numbers only follow it, so nothing is deleted or restored because of a number.
 *
 * @mixin Section
 */
trait SectionNestedSet
{
    private ?Carbon $sectionDeletedAt = null;

    /** @var list<int> */
    private array $sectionsDeletedWithIt = [];

    public static function bootNodeTrait(): void
    {
        static::saving(static function (Section $model): void {
            $model->callPendingAction();
        });

        static::deleting(static function (Section $model): void {
            if ($model->deletingAsDescendant) {
                return;
            }

            if (! static::usesSoftDelete() || $model->isForceDeleting()) {
                $model->refreshNode();
            }

            $model->deleteDescendants();
        });

        // Not static::deleted(): that name is also the section's scope for what is in the trash.
        static::registerModelEvent('deleted', static function (Section $model): void {
            $model->giveThemItsDeletionTime();
        });

        if (static::usesSoftDelete()) {
            static::restoring(static function (Section $model): void {
                $deletedAt = $model->getAttribute($model->getDeletedAtColumn());

                if ($deletedAt instanceof CarbonInterface) {
                    $model->sectionDeletedAt = new Carbon($deletedAt);
                }
            });

            static::restored(static function (Section $model): void {
                $deletedAt = $model->sectionDeletedAt;
                $model->sectionDeletedAt = null;

                if ($deletedAt instanceof Carbon) {
                    $model->restoreDescendants($deletedAt);
                }
            });
        }
    }

    /**
     * A new or moved section waits for its turn, which it keeps until the change is committed. Every other save goes
     * straight through.
     *
     * @param  array<string, mixed>  $options
     */
    public function save(array $options = []): bool
    {
        return $this->exists && $this->pending === []
            ? parent::save($options)
            : $this->inTurn(fn (): bool => parent::save($options));
    }

    public function delete(): ?bool
    {
        return $this->deletingAsDescendant ? parent::delete() : $this->inTurn(fn (): ?bool => parent::delete());
    }

    /** Setting the parent a section already has leaves it where it is, so saving a form neither moves it nor waits. */
    public function setParentIdAttribute(int|string|null $value): self
    {
        $value = is_numeric($value) && (int) $value !== 0 ? (int) $value : null;
        $saved = $this->getRawOriginal('parent_id');

        if ($this->exists && $this->pending === [] && array_key_exists('parent_id', $this->getRawOriginal()) && $value === (is_numeric($saved) ? (int) $saved : null)) {
            return $this->setParentId($value);
        }

        // The parent is looked up when the section is saved: its other attributes may not be filled in yet.
        return $value === null ? $this->makeRoot() : $this->setParentId($value)->setNodeAction('appendToParentId', $value);
    }

    /**
     * Every section has its place in the one tree, also a draft that a scope hides. A change that has its turn reads
     * the latest committed numbers, not those from when its transaction began.
     *
     * @return QueryBuilder<Section>
     */
    public function newNestedSetQuery(?string $table = null): QueryBuilder
    {
        /** @var QueryBuilder<Section> $query */
        $query = $this->newQueryWithoutScopes();

        return $this->hasTurn() ? $query->lockForUpdate() : $query;
    }

    /**
     * Every section beneath this one, in the trash or not, found through its parent, with parents before their children.
     *
     * @return list<int>
     */
    public function idsBeneath(): array
    {
        $found = [];
        $parents = [$this->number($this->getKey())];

        while ($parents !== []) {
            $children = [];

            foreach (array_chunk($parents, 500) as $chunk) {
                $children = [...$children, ...$this->newNestedSetQuery()->toBase()->whereIn('parent_id', $chunk)->pluck('id')->map($this->number(...))->all()];
            }

            // A section that leads back to itself is followed once.
            $parents = array_values(array_diff($children, $found, [$this->number($this->getKey())]));
            $found = [...$found, ...$parents];
        }

        return $found;
    }

    /**
     * A section cannot move beneath itself. Its parents say so, whatever the numbers are. Drawing a list goes by the
     * numbers, which are loaded with it.
     */
    protected function assertNotDescendant(self $node): self
    {
        $id = $this->number($this->getKey());
        $seen = [];

        for ($above = $this->number($node->getKey()); $above !== 0 && ! in_array($above, $seen, true); $above = $this->parentIdOf($above)) {
            throw_if($above === $id, LogicException::class, 'Node must not be a descendant.');
            $seen[] = $above;
        }

        return $this;
    }

    protected function getLowerBound(): int
    {
        // PostgreSQL cannot lock the rows of a max().
        return $this->number($this->newNestedSetQuery()->toBase()->orderByDesc($this->getRgtName())->limit(1)->value($this->getRgtName()));
    }

    protected function deleteDescendants(): void
    {
        $forceDeleting = $this->isForceDeleting();
        $this->sectionsDeletedWithIt = [];

        // Children before their parents, as the database may require it.
        foreach (array_chunk(array_reverse($this->idsBeneath()), 200) as $chunk) {
            $sections = ($forceDeleting ? Section::withTrashed() : Section::query())->whereKey($chunk)->get()->keyBy('id');

            foreach ($chunk as $id) {
                $section = $sections->get($id);

                if ($section instanceof Section) {
                    $section->deletingAsDescendant = true;

                    if ($forceDeleting) {
                        $section->forceDelete();
                    } elseif ($section->delete() === true) {
                        $this->sectionsDeletedWithIt[] = $id;
                    }
                }
            }
        }

        if ($forceDeleting) {
            $this->closeRoom();
            // In case the section is saved again after it was deleted.
            $this->makeRoot();
        }
    }

    protected function restoreDescendants(Carbon $deletedAt): void
    {
        foreach (array_chunk($this->idsBeneath(), 200) as $chunk) {
            Section::withTrashed()
                ->whereKey($chunk)
                ->where($this->getDeletedAtColumn(), '>=', $deletedAt->copy()->startOfSecond())
                ->update([$this->getDeletedAtColumn() => null]);
        }
    }

    /**
     * The sections beneath are deleted first. Those of a second earlier than their parent would stay in the trash when
     * it is restored, so all of them get its time.
     */
    private function giveThemItsDeletionTime(): void
    {
        $column = $this->getDeletedAtColumn();
        $deletedAt = $this->getAttributes()[$column] ?? null;

        foreach ($deletedAt === null ? [] : array_chunk($this->sectionsDeletedWithIt, 500) as $chunk) {
            $this->newNestedSetQuery()->toBase()->whereIn('id', $chunk)->update([$column => $deletedAt]);
        }

        $this->sectionsDeletedWithIt = [];
    }

    private function parentIdOf(int $id): int
    {
        return $this->number($this->newNestedSetQuery()->toBase()->where('id', $id)->value('parent_id'));
    }

    private function number(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    /** Closes the room this section had, unless the tree also placed a section there that is staying. */
    private function closeRoom(): void
    {
        [$left, $right] = [(int) $this->getLft(), (int) $this->getRgt()];
        $range = [$left, $right];

        $occupied = $right <= $left || $this->newNestedSetQuery()->toBase()
            ->where('id', '!=', $this->getKey())
            ->where(static fn (BaseBuilder $place): BaseBuilder => $place->whereBetween('_lft', $range)->orWhereBetween('_rgt', $range))
            ->limit(1)
            ->value('id') !== null;

        if (! $occupied) {
            $this->newNestedSetQuery()->makeGap($right + 1, -($right - $left + 1));
        }
    }

    /**
     * Sections share the turn that Core gives to changes of the page tree, so a change to both can never wait for itself.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $change
     * @return TResult
     */
    private function inTurn(Closure $change): mixed
    {
        // An older Core has no turns to wait for.
        return class_exists(PageTreeLock::class)
            ? PageTreeLock::run($this->getConnection(), $change)
            : $this->getConnection()->transaction($change);
    }

    private function hasTurn(): bool
    {
        return class_exists(PageTreeLock::class) && PageTreeLock::isHeld($this->getConnection());
    }
}
