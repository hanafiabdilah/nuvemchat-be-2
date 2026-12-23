<?php

namespace App\Enums\Credit;

/**
 * What moved a wallet's balance.
 *
 * `Adjustment` is the only one a human can create, and it is signed either way:
 * comping credit after an outage and clawing back a debit that should never
 * have been written are the same operation with a different sign, and both need
 * to be visible in the ledger rather than performed by editing a balance.
 *
 * The spending cases are split by what was bought rather than lumped under one
 * "debit", because they are not read the same way. `Usage` is a stream of tiny
 * amounts nobody inspects individually; `Purchase` and `Renewal` are single
 * amounts a customer will come back and ask about by name. A statement that
 * called all three the same thing would answer "where did my balance go" with a
 * list the customer still has to decode.
 */
enum CreditTransactionType: string
{
    /** A paid top-up invoice. Always positive. */
    case Topup = 'topup';
    /** One AI run charged against the balance. Always negative. */
    case Usage = 'usage';
    /** Buying an asset outright — an API Way instance, a trained agent. Negative. */
    case Purchase = 'purchase';
    /** A cycle renewal of something already owned, so far only API Way. Negative. */
    case Renewal = 'renewal';
    /**
     * Money given back because we could not deliver what it bought. Positive.
     *
     * Deliberately not folded into `Refund`, which moves the other way: that one
     * is a top-up the customer's bank took back, this one is a purchase the
     * platform failed. Same word in Portuguese, opposite direction in the
     * ledger — and a statement where "estorno" can mean either is one nobody can
     * reconcile.
     */
    case Reversal = 'reversal';
    /**
     * The unused part of a plan the workspace upgraded away from, paid into
     * the balance because the new plan's first charge could not carry it as
     * a discount (a Mercado Pago preapproval charges its fixed amount). Positive.
     */
    case PlanCredit = 'plan_credit';
    /**
     * The bonus a top-up coupon adds on top of a paid top-up. Positive.
     *
     * Its own row, never folded into the `Topup` one: the top-up row is the
     * money that arrived and has to match the gateway's statement to the cent,
     * and the bonus is credit the platform gave away on top of it.
     */
    case TopupBonus = 'topup_bonus';
    /** A top-up the bank later refunded or charged back. Negative. */
    case Refund = 'refund';
    /** A Back Office correction, either direction. */
    case Adjustment = 'adjustment';

    /**
     * A block of campaign e-mails sent through Amazon SES, bought from the
     * balance once the plan's monthly allowance is used up.
     */
    case EmailSend = 'email_send';

    public function label(): string
    {
        return match ($this) {
            self::Topup => 'Recarga',
            self::Usage => 'Uso de IA',
            self::Purchase => 'Compra',
            self::Renewal => 'Renovação',
            self::Reversal => 'Devolução',
            self::PlanCredit => 'Crédito de troca de plano',
            self::TopupBonus => 'Bônus de cupom',
            self::Refund => 'Estorno',
            self::Adjustment => 'Ajuste manual',
            self::EmailSend => 'Envio de e-mails',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $t) => $t->value, self::cases());
    }
}
