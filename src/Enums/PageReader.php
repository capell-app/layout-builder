<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Enums;

/** Who may read the page a separately fetched part belongs to. */
enum PageReader: string
{
    case Anyone = 'anyone';

    /** Closed to strangers, open to the visitor asking now: the part must never be stored for others. */
    case ThisVisitor = 'this_visitor';

    case Nobody = 'nobody';
}
