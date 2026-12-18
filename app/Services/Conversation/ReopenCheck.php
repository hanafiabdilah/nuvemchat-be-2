<?php

namespace App\Services\Conversation;

use App\Models\Conversation;
use Carbon\CarbonInterface;

/**
 * The answer to "may this closed thread be opened again, and until when".
 *
 * A value object rather than a bare bool because the refusal is the useful
 * half: the button that cannot be pressed has to say *why* — the channel's
 * reply window closed, somebody already has this contact in another thread, a
 * newer conversation exists — and each of those is a different sentence in the
 * dashboard and a different HTTP status at the endpoint.
 */
class ReopenCheck
{
    public function __construct(
        public readonly bool $allowed,
        /** Stable code the SPA words for the reader; null when allowed. */
        public readonly ?string $reason = null,
        /** When the channel's reply window closes — null on channels without one. */
        public readonly ?CarbonInterface $deadline = null,
        /**
         * The contact's thread the agent should look at instead, when that is
         * what blocks: the one already open, or the newer one.
         */
        public readonly ?Conversation $otherThread = null,
    ) {}

    public static function allow(?CarbonInterface $deadline): self
    {
        return new self(true, null, $deadline);
    }

    public static function refuse(string $reason, ?CarbonInterface $deadline = null, ?Conversation $otherThread = null): self
    {
        return new self(false, $reason, $deadline, $otherThread);
    }
}
