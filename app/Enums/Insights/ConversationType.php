<?php

namespace App\Enums\Insights;

/**
 * What kind of conversation it was. `noise` is spam, wrong numbers and the like — read, but never counted as service.
 */
enum ConversationType: string
{
    case Sale = 'sale';
    case Support = 'support';
    case SaleAndSupport = 'sale_and_support';
    case Noise = 'noise';
    case Other = 'other';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $case) => $case->value, self::cases());
    }
}
