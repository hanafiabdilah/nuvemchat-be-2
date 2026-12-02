<?php

namespace App\Enums\Insights;

/**
 * What the customer came for, as the AI analyst read the conversation.
 *
 * Only `purchase` is a sales opportunity; the rest are counted so the report
 * can say how much of the work was selling at all.
 */
enum Intent: string
{
    case Purchase = 'purchase';
    case Support = 'support';
    case Question = 'question';
    case Other = 'other';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $case) => $case->value, self::cases());
    }
}
