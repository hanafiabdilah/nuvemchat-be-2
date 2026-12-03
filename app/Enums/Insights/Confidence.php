<?php

namespace App\Enums\Insights;

/**
 * How sure the analyst is of its reading — lowered when something cannot be known from the chat.
 */
enum Confidence: string
{
    case High = 'high';
    case Medium = 'medium';
    case Low = 'low';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $case) => $case->value, self::cases());
    }
}
