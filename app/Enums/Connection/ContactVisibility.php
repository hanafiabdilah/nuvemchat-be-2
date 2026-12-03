<?php

namespace App\Enums\Connection;

/**
 * Who on a connection sees its contacts in the contact book and the CRM
 * (App\Services\Access\ContactAccess). The inbox does not ask: every
 * attendant on the connection keeps seeing its conversations either way.
 */
enum ContactVisibility: string
{
    /** Everyone who may open the connection sees all of its contacts. */
    case Team = 'team';

    /**
     * Each attendant sees the customers they handled a conversation of on
     * this connection, and those they are in charge of. For one number shared
     * by several attendants.
     */
    case Handler = 'handler';
}
