<?php

namespace App\Enums\Insights;

/**
 * Where an estimated sale value came from: said in the chat, or the business's typical sale value because none was.
 */
enum ValueSource: string
{
    case SaidInChat = 'said_in_chat';
    case TypicalSaleValue = 'typical_sale_value';
    case None = 'none';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $case) => $case->value, self::cases());
    }
}
