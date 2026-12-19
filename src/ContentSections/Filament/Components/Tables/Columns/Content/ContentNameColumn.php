<?php

declare(strict_types=1);

namespace Capell\ContentSections\Filament\Components\Tables\Columns\Content;

use Capell\ContentSections\Models\Section;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Override;

/**
 * The section's readable title, with its internal name (the slug-like handle) and any parent sections as the
 * secondary line, and badges for the page it links to and its children. Sections without a title show their name.
 */
class ContentNameColumn extends TextColumn
{
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        // The cell shows the title first, so typing what the editor reads must find the section, as well as its name.
        $this->searchable(query: fn (Builder $query, string $search): Builder => $query->where(
            fn (Builder $query): Builder => $query
                ->where('name', 'like', '%' . $search . '%')
                ->orWhereHas('translations', fn (Builder $translations): Builder => $translations->where('title', 'like', '%' . $search . '%')),
        ))
            ->sortable()
            ->wrap()
            ->weight(FontWeight::Medium)
            ->formatStateUsing(fn (?string $state, Section $record): string => $this->readableTitle($record) ?? (string) $state)
            ->description(function (Section $record): ?HtmlString {
                $lines = [];

                if ($this->readableTitle($record) !== null) {
                    $lines[] = e((string) $record->name);
                }

                /** @var Collection<int, Section> $ancestors */
                $ancestors = $record->relationLoaded('ancestors')
                    ? $record->getRelation('ancestors')
                    : $record->ancestors()->get();

                if ($ancestors->isNotEmpty()) {
                    $lines[] = $ancestors->map(fn (Section $ancestor): string => e((string) $ancestor->name))->implode(' &raquo; ');
                }

                return $lines === [] ? null : new HtmlString(implode(' &middot; ', $lines));
            })
            ->suffix(function (Section $record): ?HtmlString {
                $count = $this->getChildCount($record);
                $pageName = $this->linkedPageName($record);

                if ($count === 0 && $pageName === null) {
                    return null;
                }

                return new HtmlString(view('capell-content-sections::tables.columns.children-badge', [
                    'count' => $count,
                    'pageName' => $pageName,
                ])->render());
            });
    }

    /** The title from the section's translation, without markup, or null when it has none or it repeats the name. */
    private function readableTitle(Section $record): ?string
    {
        $title = trim(strip_tags((string) $record->translation?->title));

        return $title === '' || $title === $record->name ? null : $title;
    }

    private function linkedPageName(Section $record): ?string
    {
        if (! $record->relationLoaded('linkedPage') && data_get($record->meta, 'linked_pageable_id') === null) {
            return null;
        }

        $page = $record->linkedPage;

        if (! $page instanceof Model) {
            return null;
        }

        $name = $page->getAttribute('name');
        $name = is_string($name) ? trim($name) : '';

        return $name === '' ? null : $name;
    }

    private function getChildCount(Section $record): int
    {
        if ($record->getAttributeValue('children_count') === null) {
            $record->loadCount('children');
        }

        return (int) $record->children_count;
    }
}
