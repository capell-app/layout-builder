<?php

declare(strict_types=1);

namespace Capell\ContentSections\Actions;

use Capell\ContentSections\Data\SectionMediaData;
use Capell\ContentSections\Models\Section;
use Capell\Core\Contracts\Media\MediaContract;
use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Enums\MediaConversionEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Media as CoreMedia;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Media\MediaModel;
use Capell\Core\Support\Media\VisitorMedia;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Config;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Resolves a media reference stored in section meta to public-safe render data.
 *
 * A reference is a Spatie media uuid. It resolves only when the media is an image attached to this
 * section's block media collection, still exists, and is served from a publicly visible disk with a
 * plain URL. Anything else returns null so callers fall back to text-only output.
 */
final class ResolveSectionMediaAction
{
    use AsFake;
    use AsObject;

    public function handle(Section $section, mixed $reference, ?Language $language = null): ?SectionMediaData
    {
        if (! is_string($reference) || $reference === '') {
            return null;
        }

        $collection = $section->getMedia(Section::BLOCK_MEDIA_COLLECTION);

        // Alt text lives in translations; load them once for the whole collection, not per image.
        new EloquentCollection($collection->filter(static fn (Media $item): bool => $item instanceof CoreMedia)->all())
            ->loadMissing('translations.language');

        $media = $collection->first(static fn (Media $item): bool => $item->uuid === $reference);

        return $media instanceof Media ? $this->describe($media, $language) : null;
    }

    /** The picture of the section itself, chosen in the field every picture type offers. */
    public function picture(Section $section, ?Language $language = null): ?SectionMediaData
    {
        $collection = $section->getMedia(MediaCollectionEnum::Image->value);

        new EloquentCollection($collection->filter(static fn (Media $item): bool => $item instanceof CoreMedia)->all())
            ->loadMissing('translations.language');

        $media = $collection->first();

        return $media instanceof Media ? $this->describe($media, $language) : null;
    }

    /**
     * The pictures of one content block. A picture chosen from a library is named in the block itself. An uploaded one
     * is kept on the text of its language and names the blocks that show it. A picture that names no block shows in
     * every block that has none of its own.
     *
     * @param  array<array-key, mixed>  $data  the block's settings
     * @return list<SectionMediaData>
     */
    public function contentBlock(Translation $translation, array $data, ?Language $language = null): array
    {
        $chosen = $this->fromLibrary(Arr::wrap($data['media_id'] ?? null));

        if ($chosen !== []) {
            return $chosen;
        }

        $translation->loadMissing('media');
        $collection = $translation->getMedia('media');

        new EloquentCollection($collection->filter(static fn (Media $item): bool => $item instanceof CoreMedia)->all())
            ->loadMissing('translations.language');

        $block = data_get($data, '__capell.instance_id');
        $blocks = static fn (Media $item): array => Arr::wrap($item->getCustomProperty('blocks'));
        $own = $collection->filter(static fn (Media $item): bool => is_string($block) && in_array($block, $blocks($item), true));
        $shown = $own->isEmpty() ? $collection->filter(static fn (Media $item): bool => $blocks($item) === []) : $own;

        return array_values(array_filter(array_map(
            fn (Media $item): ?SectionMediaData => $this->describe($item, $language),
            $shown->values()->all(),
        )));
    }

    /**
     * Pictures of a library that a package brings, which belong to no record and are named by their number.
     *
     * @param  array<array-key, mixed>  $keys
     * @return list<SectionMediaData>
     */
    private function fromLibrary(array $keys): array
    {
        $library = MediaModel::class();

        // Core's own pictures belong to the record they were uploaded for, so nobody chooses them by number.
        if (is_a($library, Media::class, true) || ! is_a($library, MediaContract::class, true)) {
            return [];
        }

        $pictures = [];

        foreach (array_filter($keys, is_numeric(...)) as $key) {
            $picture = MediaModel::query()->whereKey((int) $key)->first();

            if (! $picture instanceof MediaContract
                || ! str_starts_with($picture->getMimeType(), 'image/')
                || ! VisitorMedia::mayBeShown($picture)) {
                continue;
            }

            $url = $picture->getUrl();

            if ($url === '') {
                continue;
            }

            $width = $picture->getAttribute('width');
            $height = $picture->getAttribute('height');
            $alt = $picture->getAttribute('alt');
            $srcset = $picture->getSrcset();

            $pictures[] = new SectionMediaData(
                url: $url,
                alt: is_string($alt) && trim($alt) !== '' ? trim($alt) : null,
                width: is_numeric($width) ? (int) $width : null,
                height: is_numeric($height) ? (int) $height : null,
                srcset: $srcset === '' ? null : $srcset,
            );
        }

        return $pictures;
    }

    private function describe(Media $media, ?Language $language): ?SectionMediaData
    {
        if (! str_starts_with((string) $media->mime_type, 'image/')) {
            return null;
        }

        if (Config::get(sprintf('filesystems.disks.%s.visibility', $media->disk)) !== 'public') {
            return null;
        }

        $url = $media->getUrl();

        // A signed or tokenised URL would expire and would expose its signature in cached output.
        if ($url === '' || str_contains($url, '?') || str_contains($url, '#')) {
            return null;
        }

        // Core's media metadata owns alt text: a decorative image yields an empty alt, an image without
        // alt text yields null so the caller can fall back to the adjacent visible name.
        $width = $media->getCustomProperty('width');
        $height = $media->getCustomProperty('height');

        return new SectionMediaData(
            url: $url,
            alt: $media instanceof CoreMedia ? $this->alt($media, $language) : null,
            width: is_numeric($width) ? (int) $width : null,
            height: is_numeric($height) ? (int) $height : null,
            srcset: $this->srcset($media),
        );
    }

    /** The smaller copies the theme's own pictures offer, so a phone does not load the original. */
    private function srcset(Media $media): ?string
    {
        $srcset = $media->hasResponsiveImages() ? $media->getSrcset() : collect(MediaConversionEnum::defaultDimensionsByConversionValue())
            ->filter(fn (array $dimensions, string $conversion): bool => $media->hasGeneratedConversion($conversion))
            ->map(fn (array $dimensions, string $conversion): string => $media->getUrl($conversion) . ' ' . $dimensions['width'] . 'w')
            ->implode(', ');

        return $srcset === '' ? null : $srcset;
    }

    /**
     * Alt text in the requested language, falling back to the default language when that language has
     * no translation or no alt text. A decorative flag always yields an empty alt.
     */
    private function alt(CoreMedia $media, ?Language $language): ?string
    {
        $metadata = $media->localizedMetadata($language);

        if ($language instanceof Language && ($metadata->languageId === null || (! $metadata->decorative && trim((string) $metadata->alt) === ''))) {
            $metadata = $media->localizedMetadata();
        }

        if ($metadata->decorative) {
            return '';
        }

        $text = trim((string) $metadata->alt);

        return $text !== '' ? $text : null;
    }
}
