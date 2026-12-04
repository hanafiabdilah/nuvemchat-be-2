<?php

namespace App\Enums\Prospecting;

enum CrawlStatus: string
{
    case Pending = 'pending';
    case Done = 'done';
    case Failed = 'failed';

    /** No website to read, or the site refuses robots. */
    case Skipped = 'skipped';
}
