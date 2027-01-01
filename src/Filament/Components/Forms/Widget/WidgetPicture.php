<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Components\Forms\Widget;

use Capell\Core\Actions\ResolveImageSourceDataAction;
use Capell\Core\Data\ImageSourceData;
use Capell\LayoutBuilder\Filament\Components\Forms\WidgetFileUpload;
use Filament\Forms\Components\Field;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

/**
 * One picture of a widget. A picture that is set shows as the picture, with Replace. What it shows, for people who
 * cannot see it, stays in sight until that is saved; its address, caption and the like are behind one line.
 */
final class WidgetPicture extends Component
{
    /** Marks the field that holds the address of the picture. */
    public const string ADDRESS = 'picture-address';

    private const string UPLOAD = 'upload';

    private const string DESCRIPTION = 'description';

    private const string MORE = 'more';

    protected string $view = 'capell-layout-builder::filament.components.widget-picture';

    private ?string $address = null;

    /**
     * @param  list<Component>  $description  the words for people who cannot see the picture
     * @param  list<Component>  $more  its address, its caption, and what else only some pictures need
     * @param  string|null  $address  the name of the field, among those, that holds the address of a picture that is not uploaded
     */
    public static function make(WidgetFileUpload $upload, array $description, array $more = [], ?string $address = null): self
    {
        $picture = resolve(self::class);
        $picture->configure();
        $picture->address = $address;

        foreach ($more as $component) {
            if ($component instanceof Field && $component->getName() === $address) {
                $component->meta(self::ADDRESS, true);
            }
        }

        return $picture
            ->childComponents([$upload], self::UPLOAD)
            ->childComponents($description, self::DESCRIPTION)
            ->childComponents($more, self::MORE);
    }

    /**
     * Adds a field that belongs to the picture's further settings.
     */
    public function withMore(Component $component): self
    {
        return $this->childComponents([...$this->componentsOf(self::MORE), $component], self::MORE);
    }

    /** @return list<Component> */
    public function allComponents(): array
    {
        return [...$this->componentsOf(self::UPLOAD), ...$this->componentsOf(self::DESCRIPTION), ...$this->componentsOf(self::MORE)];
    }

    public function uploadSchema(): ?Schema
    {
        return $this->getChildSchema(self::UPLOAD);
    }

    public function descriptionSchema(): ?Schema
    {
        return $this->getChildSchema(self::DESCRIPTION);
    }

    public function moreSchema(): ?Schema
    {
        return $this->getChildSchema(self::MORE);
    }

    public function pictureName(): string|Htmlable|null
    {
        return $this->uploadField()?->getLabel();
    }

    public function hasPicture(): bool
    {
        return filled($this->uploaded()) || filled($this->typedAddress());
    }

    /** What the panel shows as the picture. Null for a file that was only just chosen: the upload field shows that itself. */
    public function pictureUrl(): ?string
    {
        $uploaded = $this->uploaded();

        if (is_string($uploaded) && $uploaded !== '') {
            return $this->uploadField()?->getDisk()->url($uploaded);
        }

        // The page draws an address by the same rule, so a picture that it refuses is not shown here either.
        $source = filled($uploaded) || $this->typedAddress() === null ? null : ResolveImageSourceDataAction::run($this->typedAddress());

        return $source instanceof ImageSourceData && $source->isRenderable() ? $source->url : null;
    }

    /** The description moves behind the line once it is saved, and never while somebody types it. */
    public function descriptionIsInSight(): bool
    {
        if (! $this->hasPicture()) {
            return false;
        }

        $description = $this->descriptionField()?->getRawState();
        $record = $this->getRecord();
        $stored = $record instanceof Model ? Arr::flatten((array) $record->getAttribute('meta')) : [];

        return blank($description) || ! in_array($description, $stored, true);
    }

    private function uploaded(): mixed
    {
        return Arr::first(Arr::wrap($this->uploadField()?->getRawState()));
    }

    private function typedAddress(): ?string
    {
        $address = $this->address === null ? null : $this->makeGetUtility()($this->address);

        return is_string($address) && trim($address) !== '' ? trim($address) : null;
    }

    private function uploadField(): ?WidgetFileUpload
    {
        $upload = Arr::first($this->uploadSchema()?->getComponents(withHidden: true) ?? []);

        return $upload instanceof WidgetFileUpload ? $upload : null;
    }

    private function descriptionField(): ?Field
    {
        $description = Arr::first($this->descriptionSchema()?->getComponents(withHidden: true) ?? []);

        return $description instanceof Field ? $description : null;
    }

    /** @return list<Component> */
    private function componentsOf(string $key): array
    {
        $components = $this->childComponents[$key] ?? [];

        return is_array($components) ? array_values(array_filter($components, static fn (mixed $component): bool => $component instanceof Component)) : [];
    }
}
