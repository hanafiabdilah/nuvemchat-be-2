<?php

namespace App\Enums\Insights;

/**
 * Why a sale was lost — a closed list, because the report adds them up. The words for each live in the dashboard (lib/insights.ts).
 */
enum LostReason: string
{
    case None = 'none';
    case Price = 'price';
    case Unavailable = 'unavailable';
    case SlowOrNoReply = 'slow_or_no_reply';
    case WrongOrUnclearInfo = 'wrong_or_unclear_info';
    case PaymentProblem = 'payment_problem';
    case ChoseCompetitor = 'chose_competitor';
    case JustBrowsing = 'just_browsing';
    case Unknown = 'unknown';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $case) => $case->value, self::cases());
    }
}
