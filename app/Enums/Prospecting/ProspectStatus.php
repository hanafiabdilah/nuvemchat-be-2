<?php

namespace App\Enums\Prospecting;

enum ProspectStatus: string
{
    case New = 'new';

    /** Already in the workspace: a company, customer or contact matched it. */
    case Known = 'known';

    case Imported = 'imported';

    /** Set aside by somebody; kept so a later search does not offer it again. */
    case Discarded = 'discarded';
}
