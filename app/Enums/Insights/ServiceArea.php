<?php

namespace App\Enums\Insights;

/**
 * The parts of serving a customer an attendant is reviewed on.
 *
 * A closed list for the same reason as LostReason: "what does Ana most need to
 * work on" is a count, and only codes can be counted. The tip itself is free
 * text, written for the person, and travels with its code.
 */
enum ServiceArea: string
{
    case ResponseTime = 'response_time';
    case Clarity = 'clarity';
    case Empathy = 'empathy';
    case ProductKnowledge = 'product_knowledge';
    case ObjectionHandling = 'objection_handling';
    case Closing = 'closing';
    case FollowUp = 'follow_up';
    case Upselling = 'upselling';
    case Personalization = 'personalization';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $case) => $case->value, self::cases());
    }
}
