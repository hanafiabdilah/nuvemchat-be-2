<?php

namespace App\Enums\Insights;

/**
 * How a conversation ended as a sale. `won` is overruled by the sales ledger whenever it has something to say: a payment the platform confirmed is a fact, the model's reading of the chat is an opinion.
 */
enum Outcome: string
{
    case Won = 'won';
    case Lost = 'lost';
    case Open = 'open';
    case NotASale = 'not_a_sale';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $case) => $case->value, self::cases());
    }
}
