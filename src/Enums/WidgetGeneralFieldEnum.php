<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Enums;

/** The fields every widget's form can offer. A widget says which of them its page shows. */
enum WidgetGeneralFieldEnum: string
{
    /** The heading and the text. */
    case Words = 'words';

    /** The list of buttons. */
    case Buttons = 'buttons';

    /** The one general picture. */
    case Picture = 'picture';
}
