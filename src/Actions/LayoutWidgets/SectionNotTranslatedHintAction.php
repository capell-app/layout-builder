<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions\LayoutWidgets;

use Capell\ContentSections\Filament\Resources\Sections\SectionResource;
use Capell\ContentSections\Models\Section;
use Capell\Core\Models\Language;
use Illuminate\Support\Facades\Gate;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Says that a saved section has no words in the language of the page. Only for somebody who edits the page.
 *
 * @method static string run(Section $section, Language $language)
 */
final class SectionNotTranslatedHintAction
{
    use AsFake;
    use AsObject;

    public function handle(Section $section, Language $language): string
    {
        $url = Gate::allows('update', $section)
            ? rescue(static fn (): string => SectionResource::getUrl('edit', ['record' => $section]), null, false)
            : null;

        return view('capell-layout-builder::components.layout-widgets.empty-hint', [
            'name' => $section->name,
            'fill' => 'words',
            'message' => $url === null
                ? __('capell-layout-builder::message.section_not_translated_ask', ['language' => $language->name])
                : __('capell-layout-builder::message.section_not_translated', ['language' => $language->name]),
            'isLink' => $url !== null,
            'url' => $url,
        ])->render();
    }
}
