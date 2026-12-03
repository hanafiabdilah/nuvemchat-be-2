<?php

namespace App\Enums\Insights;

/**
 * A service mistake, in the fixed categories the report counts. `outage_or_product_problem` is the one that is never a service mistake: it is reported apart, under product and operations.
 */
enum IssueCategory: string
{
    case WrongFact = 'wrong_fact';
    case PromiseWithoutAction = 'promise_without_action';
    case IgnoredHumanRequest = 'ignored_human_request';
    case MadeCustomerRepeat = 'made_customer_repeat';
    case QuestionNotAnswered = 'question_not_answered';
    case MissedSale = 'missed_sale';
    case NoFollowUp = 'no_follow_up';
    case WrongLanguage = 'wrong_language';
    case SensitiveData = 'sensitive_data';
    case Tone = 'tone';
    case ToolFailure = 'tool_failure';
    case OutageOrProductProblem = 'outage_or_product_problem';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $case) => $case->value, self::cases());
    }
}
