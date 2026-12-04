<?php

namespace App\Enums\Prospecting;

enum SearchStatus: string
{
    /** Waiting for a worker. */
    case Queued = 'queued';

    /** Reading the CNPJ register and Overture, then merging. */
    case Searching = 'searching';

    /** The list exists; websites are still being read for contacts. */
    case Enriching = 'enriching';

    case Completed = 'completed';

    /** Neither source answered. */
    case Failed = 'failed';

    public function isRunning(): bool
    {
        return in_array($this, [self::Queued, self::Searching, self::Enriching], true);
    }
}
