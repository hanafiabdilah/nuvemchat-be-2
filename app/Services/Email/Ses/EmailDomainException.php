<?php

namespace App\Services\Email\Ses;

/** A sender domain request refused, with a code the dashboard translates. */
class EmailDomainException extends \RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}
