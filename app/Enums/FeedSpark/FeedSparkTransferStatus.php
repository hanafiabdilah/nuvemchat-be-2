<?php

namespace App\Enums\FeedSpark;

enum FeedSparkTransferStatus: string
{
    /** Debited here, not yet confirmed by Feed Spark — maybe credited, maybe not. */
    case Pending = 'pending';
    /** Feed Spark answered 200/201: credited exactly once. */
    case Completed = 'completed';
    /** Feed Spark refused it (4xx): nothing was credited and the debit was given back. */
    case Reversed = 'reversed';
}
