<?php

namespace App\Enums\Insights;

/**
 * Who caused a mistake. `operations` (an outage, a payment or product problem) is never blamed on the service.
 */
enum IssueCause: string
{
    case AiAgent = 'ai_agent';
    case Human = 'human';
    case Operations = 'operations';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $case) => $case->value, self::cases());
    }
}
