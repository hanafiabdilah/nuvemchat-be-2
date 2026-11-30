<?php

namespace App\Services\Contact;

use App\Models\Connection;
use App\Models\Contact;

class ContactService
{
    public function addContact(Connection $connection, array $data): Contact
    {
        $channel = ContactChannelFactory::make($connection->channel);
        $contact = $channel->addContact($connection, $data);

        // Whoever answers this connection is who added them, so they must be
        // able to see them before the first message goes out.
        ContactConnections::link($contact, $connection);

        return $contact;
    }
}
