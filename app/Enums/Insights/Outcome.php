<?php

namespace App\Enums\Insights;

/**
 * How a sales opportunity ended.
 *
 * `won` is overruled by the sales ledger whenever the ledger has something to
 * say: a payment the platform confirmed is a fact, the model's reading of the
 * chat is an opinion. `none` is a conversation that was never about buying.
 */
enum Outcome: string
{
    case Won = 'won';
    case Lost = 'lost';
    case Open = 'open';
    case None = 'none';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $case) => $case->value, self::cases());
    }
}
