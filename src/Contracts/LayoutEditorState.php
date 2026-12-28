<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Contracts;

use Capell\Core\Models\Layout;
use Capell\Core\Models\Site;

/**
 * The layout an authorised editor is changing, including unsaved containers, and the site it is for.
 * Companion widget schemas read it instead of depending on the editor component.
 */
interface LayoutEditorState
{
    public Layout $layout { get; }

    /**
     * @var array<string, array<string, mixed>>|null
     */
    public ?array $containers { get; }

    /** The site of the page that is edited, or of the layout. Null when the layout belongs to no site. */
    public function getSite(): ?Site;
}
