<?php

namespace App\Services\Email\Ses;

/** The workspace's currency has no exchange rate, so a block cannot be priced. */
class PriceUnavailableException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Campaign e-mails cannot be priced in this workspace\'s currency yet.');
    }
}
