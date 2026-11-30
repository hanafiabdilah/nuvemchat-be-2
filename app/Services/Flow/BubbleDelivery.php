<?php

namespace App\Services\Flow;

/**
 * What happened to one bubble of a Message node.
 *
 * Four answers, not two, because "it did not go out" splits into two very
 * different situations and the flow has to act differently on each: a channel
 * we could not reach at all is worth trying again in a few seconds, while a
 * channel that answered no is not, and retrying it only delays the moment
 * somebody finds out.
 *
 * The fourth is a channel that never said: the bubble is in the thread, marked
 * unconfirmed, and the customer may or may not have it. The flow stops there
 * like any other failure — what follows assumes it arrived — but is never
 * retried, and the note does not claim it was not delivered.
 *
 * `reason` is already copy written for a person — it comes out of
 * MessageService::guard(), which translated whatever the channel said. That is
 * what lets it go straight into the note left in the thread.
 */
final class BubbleDelivery
{
    private function __construct(
        public readonly bool $sent,
        public readonly bool $retriable,
        public readonly ?string $reason,
        public readonly bool $unconfirmed = false,
    ) {}

    public static function sent(): self
    {
        return new self(true, false, null);
    }

    /** Nothing reached the channel, so sending again cannot duplicate it. */
    public static function retriable(string $reason): self
    {
        return new self(false, true, $reason);
    }

    /** It may have reached the customer, so it must not be sent again. */
    public static function unconfirmed(): self
    {
        return new self(false, false, 'O WhatsApp não confirmou o envio da mensagem, que pode ter chegado ao cliente.', unconfirmed: true);
    }

    public static function failed(?string $reason): self
    {
        return new self(false, false, $reason);
    }
}
