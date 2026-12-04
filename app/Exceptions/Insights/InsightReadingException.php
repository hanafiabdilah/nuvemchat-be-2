<?php

namespace App\Exceptions\Insights;

use RuntimeException;

/**
 * Why a reading did not produce a result, sorted by what to do about it —
 * the whole retry policy hangs on this (Dec 2026: one conversation was read
 * 24 times because every failure was treated as worth another paid try).
 *
 * - content: about this conversation as it is now (the model refused it, its
 *   answer did not fit, it came back unreadable). Asking again gets the same
 *   answer at the same price, so it is never retried until the conversation
 *   or the workspace's rules change.
 * - retry:   the provider said "not now" (429, overloaded). Try again after
 *   `retryAfter` seconds, a bounded number of times.
 * - stop:    nothing else in the run can succeed either (the key has no
 *   credits, the analyst agent could not be set up). The run stops with the
 *   reason on screen.
 */
class InsightReadingException extends RuntimeException
{
    public const CONTENT = 'content';

    public const RETRY = 'retry';

    public const STOP = 'stop';

    public function __construct(
        public readonly string $kind,
        public readonly string $reason,
        string $message,
        public readonly ?int $retryAfter = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function content(string $reason, string $message): self
    {
        return new self(self::CONTENT, $reason, $message);
    }

    public static function retry(string $reason, string $message, int $retryAfter): self
    {
        return new self(self::RETRY, $reason, $message, max(1, min($retryAfter, 300)));
    }

    public static function stop(string $reason, string $message, ?\Throwable $previous = null): self
    {
        return new self(self::STOP, $reason, $message, previous: $previous);
    }
}
