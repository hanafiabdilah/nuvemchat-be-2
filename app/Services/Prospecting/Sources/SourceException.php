<?php

namespace App\Services\Prospecting\Sources;

use RuntimeException;

/**
 * A source that could not answer. The `code` ends up in the search's warnings
 * and the dashboard words it; the provider's own message only goes to the log.
 */
class SourceException extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
