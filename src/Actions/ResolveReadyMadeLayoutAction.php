<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions;

use Capell\Core\Models\Layout;
use Capell\LayoutBuilder\Enums\ReadyMadeLayout;
use Capell\LayoutBuilder\Enums\WidgetTypeEnum;
use Capell\LayoutBuilder\Models\Widget;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Finds the site's copy of a ready-made layout, or makes it from the layout the page
 * already uses. The copy keeps every area of that layout and replaces the widgets in its
 * main area: page content for an article; a hero, page content and a call to action for a
 * landing page; page content and a form for a contact page. Widgets the site does not
 * have are left out, so a new site still gets a working layout.
 *
 * @method static Layout run(ReadyMadeLayout $readyMade, Layout $base)
 */
final class ResolveReadyMadeLayoutAction
{
    use AsFake;
    use AsObject;

    private const string PAGE_CONTENT_WIDGET = 'page-content';

    private const string FORM_COMPONENT = 'capell-form-builder::widget.form';

    public function handle(ReadyMadeLayout $readyMade, Layout $base): Layout
    {
        // Layout keys are unique across sites, so each site's copy carries the site id.
        $key = $readyMade->layoutKey() . ($base->site_id !== null ? '-site-' . $base->site_id : '');
        $existing = Layout::query()->where('key', $key)->first();

        if ($existing instanceof Layout) {
            return $existing;
        }

        $containers = is_array($base->containers) ? $base->containers : [];
        $mainKey = $this->mainContainerKey($containers);
        $main = is_array($containers[$mainKey] ?? null) ? $containers[$mainKey] : [];
        $main['widgets'] = $this->widgetsFor($readyMade);
        $containers[$mainKey] = $main;

        $layout = $base->replicate(['default']);
        // Said as the copy button says it, so that whoever listens knows which layout this one comes from.
        event('cloner::cloning: ' . $layout::class, [$layout, $base]);
        $layout->forceFill([
            'name' => $readyMade->label(),
            'key' => $key,
            'default' => false,
            'containers' => $containers,
        ])->save();

        return $layout;
    }

    /**
     * The area that holds the page content widget, else one called main, else the first.
     *
     * @param  array<array-key, mixed>  $containers
     */
    private function mainContainerKey(array $containers): string
    {
        foreach ($containers as $key => $container) {
            $widgets = is_array($container) && is_array($container['widgets'] ?? null) ? $container['widgets'] : [];

            foreach ($widgets as $widget) {
                if (is_array($widget) && ($widget['widget_key'] ?? null) === self::PAGE_CONTENT_WIDGET) {
                    return (string) $key;
                }
            }
        }

        if (array_key_exists('main', $containers) || $containers === []) {
            return 'main';
        }

        return (string) array_key_first($containers);
    }

    /** @return list<array{widget_key: string, occurrence: int}> */
    private function widgetsFor(ReadyMadeLayout $readyMade): array
    {
        $keys = match ($readyMade) {
            ReadyMadeLayout::Article => [self::PAGE_CONTENT_WIDGET],
            ReadyMadeLayout::LandingPage => [
                $this->firstOfType([WidgetTypeEnum::HeroBanner, WidgetTypeEnum::Hero]),
                self::PAGE_CONTENT_WIDGET,
                $this->firstOfType([WidgetTypeEnum::CTASection]),
            ],
            ReadyMadeLayout::Contact => [self::PAGE_CONTENT_WIDGET, $this->firstForm()],
        };

        $available = Widget::query()
            ->where('status', true)
            ->whereIn('key', array_filter($keys))
            ->pluck('key')
            ->all();

        $widgets = [];

        foreach ($keys as $key) {
            if ($key !== null && in_array($key, $available, true)) {
                $widgets[] = ['widget_key' => $key, 'occurrence' => 1];
            }
        }

        return $widgets;
    }

    /** @param  list<WidgetTypeEnum>  $types */
    private function firstOfType(array $types): ?string
    {
        foreach ($types as $type) {
            $key = Widget::query()
                ->where('status', true)
                ->whereHas('blueprint', fn ($query) => $query->where('key', $type->value))
                ->orderBy('id')
                ->value('key');

            if (is_string($key)) {
                return $key;
            }
        }

        return null;
    }

    private function firstForm(): ?string
    {
        return Widget::query()
            ->where('status', true)
            ->with('blueprint')
            ->orderBy('id')
            ->get()
            ->first(fn (Widget $widget): bool => $widget->getMetaComponent() === self::FORM_COMPONENT)
            ?->key;
    }
}
