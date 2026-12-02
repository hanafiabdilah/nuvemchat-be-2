<?php

namespace App\Enums\Insights;

/**
 * Why a sale was lost — a closed list, because the report adds them up.
 *
 * A free sentence per conversation reads well once and cannot be counted; the
 * sentence is kept next to the code (`lost_reason_detail`) for the person who
 * opens one conversation.
 */
enum LostReason: string
{
    case Price = 'price';
    case SlowResponse = 'slow_response';
    case NoFollowUp = 'no_follow_up';
    case Unavailable = 'unavailable';
    case Competitor = 'competitor';
    case Payment = 'payment';
    case MissingInformation = 'missing_information';
    case NotInterested = 'not_interested';
    case Other = 'other';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $case) => $case->value, self::cases());
    }
}
