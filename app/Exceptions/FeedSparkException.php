<?php

namespace App\Exceptions;

use Exception;

/**
 * A Feed Spark partner API call that did not succeed.
 *
 * Feed Spark answers with a stable `code` (`not_linked`, `account_disabled`,
 * `reference_conflict`, …) and an `error` sentence written for developers. The
 * code is what this platform branches on; the sentence goes to the log only —
 * Feed Spark's own guide says never to show it to the end customer.
 *
 * `status` 0 means the request never got an answer (timeout, DNS, refused
 * connection): for a transfer that is "maybe credited", never "not credited".
 */
class FeedSparkException extends Exception
{
    public const UNCONFIGURED = 'unconfigured';

    public const UNREACHABLE = 'unreachable';

    public const NOT_LINKED = 'not_linked';

    public const ACCOUNT_DISABLED = 'account_disabled';

    public const UNAUTHORIZED = 'unauthorized';

    public function __construct(
        public readonly string $errorCode,
        public readonly int $status = 0,
        public readonly ?string $upstreamMessage = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct("Feed Spark: {$errorCode} (HTTP {$status})".($upstreamMessage ? " — {$upstreamMessage}" : ''), 0, $previous);
    }

    /** Feed Spark refused the request: nothing happened on its side. */
    public function isRefusal(): bool
    {
        return $this->status >= 400 && $this->status < 500 && $this->status !== 429;
    }
}
