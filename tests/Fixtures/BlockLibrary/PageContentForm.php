<?php

declare(strict_types=1);

namespace Capell\BlockLibrary\Tests\Fixtures;

use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Livewire\Component;

/** The smallest screen that can hold a form with the content of a page. */
final class PageContentForm extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    /** @var array<string, mixed> */
    public array $data = [];
}
