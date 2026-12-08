<?php

namespace App\Services\Contact;

use App\Enums\Connection\Channel;
use App\Enums\Conversation\Status;
use App\Events\ConversationUpdated;
use App\Models\Connection;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Customer;
use App\Services\Crm\CrmTimeline;
use App\Services\Crm\CustomerResolver;
use App\Support\PhoneVariants;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * An entry of the address book of the phone a WhatsApp connection runs on,
 * saved as a contact with the name the seller gave it.
 *
 * Three ways in, one set of rules: the API Way `Contact` webhook (a contact
 * saved or edited on the phone), the "Import phone contacts" job (the book
 * that already exists) and the Coexistence `smb_app_state_sync` webhook.
 *
 *  - Never a duplicate. The contact is looked up by the number in both
 *    spellings of a Brazilian mobile (PhoneVariants: WhatsApp reports
 *    whichever it has on file, a spreadsheet import may hold the other), then
 *    by the `@lid` alias. A contact that exists only has its name updated;
 *    its `external_id` never changes.
 *  - The name follows Contact::mayTakeNameFrom(): manual > address book >
 *    push name. The customer in the CRM takes it too, unless a person named
 *    that customer (see customerNameIsAutomatic()).
 *  - No name, nothing happens: a contact deleted from the phone arrives with
 *    no name, and deleting it on the phone is not a reason to delete it here.
 *  - A `@lid` with no number and no contact holding it is ignored, never
 *    stored as an identity — the rule the message handler follows too.
 *
 * Names are never logged (LGPD).
 */
final class PhoneBookContacts
{
    public const CREATED = 'created';

    public const UPDATED = 'updated';

    public const UNCHANGED = 'unchanged';

    public const IGNORED = 'ignored';

    private const MAX_NAME_LENGTH = 255;

    public function __construct(private readonly CustomerResolver $resolver) {}

    /**
     * @param  string|null  $phone  digits only, country code included
     * @param  string|null  $lid  "<id>@lid"
     * @param  bool  $createMissing  false = only rename contacts that already exist
     * @return string one of the constants above
     */
    public function save(Connection $connection, ?string $phone, ?string $lid, ?string $name, bool $createMissing = true): string
    {
        $name = self::usableName($name);
        $phone = self::usablePhone($phone);
        $lid = $lid !== null && str_ends_with($lid, '@lid') ? $lid : null;

        if ($name === null || ($phone === null && $lid === null)) {
            return self::IGNORED;
        }

        $key = 'phonebook-contact:'.$connection->tenant_id.':'.($phone ?? $lid);

        try {
            return Cache::lock($key, 10)->block(5, fn () => $this->saveLocked($connection, $phone, $lid, $name, $createMissing));
        } catch (LockTimeoutException) {
            // The other writer is saving the same entry; doing it again is
            // harmless and better than dropping a name the seller just typed.
            return $this->saveLocked($connection, $phone, $lid, $name, $createMissing);
        }
    }

    private function saveLocked(Connection $connection, ?string $phone, ?string $lid, string $name, bool $createMissing): string
    {
        $contact = $this->find($connection, $phone, $lid);

        if ($contact) {
            ContactConnections::link($contact, $connection);
            $this->rememberLid($contact, $lid);

            return $this->rename($connection, $contact, $name) ? self::UPDATED : self::UNCHANGED;
        }

        if ($phone === null || ! $createMissing) {
            return self::IGNORED;
        }

        $contact = Contact::createFromExternalData($connection, $phone, $name, $phone, nameSource: Contact::NAME_SOURCE_PHONEBOOK);
        $this->rememberLid($contact, $lid);

        return $contact->wasRecentlyCreated ? self::CREATED : self::UNCHANGED;
    }

    /**
     * What save() would do with this entry, without writing anything — the
     * import preview. Same lookup, same name rules; save() checks them again
     * when the row is confirmed, so a preview that went stale never wins.
     *
     * @return array{action: string, reason: ?string, phone: ?string, lid: ?string, name: ?string,
     *               contact_id: ?int, name_before: ?string, customer_before: ?string, customer_after: ?string}
     *         action: create | rename | same (no visible change) | locked | ignored
     */
    public function plan(Connection $connection, ?string $phone, ?string $lid, ?string $name): array
    {
        $name = self::usableName($name);
        $phone = self::usablePhone($phone);
        $lid = $lid !== null && str_ends_with($lid, '@lid') ? $lid : null;

        $row = [
            'action' => 'ignored', 'reason' => null, 'phone' => $phone, 'lid' => $lid, 'name' => $name,
            'contact_id' => null, 'name_before' => null, 'customer_before' => null, 'customer_after' => null,
        ];

        if ($name === null) {
            return ['reason' => 'no_name'] + $row;
        }

        if ($phone === null && $lid === null) {
            return ['reason' => 'not_person'] + $row;
        }

        $contact = $this->find($connection, $phone, $lid);

        if (! $contact) {
            return $phone === null
                ? ['reason' => 'unknown_lid'] + $row
                : ['action' => 'create'] + $row;
        }

        $row['contact_id'] = $contact->id;
        $row['name_before'] = (string) $contact->name;
        // An existing contact keeps its own number; show that one.
        $row['phone'] = ctype_digit((string) $contact->external_id) ? (string) $contact->external_id : $phone;

        if (! $contact->mayTakeNameFrom(Contact::NAME_SOURCE_PHONEBOOK)) {
            return ['action' => 'locked'] + $row;
        }

        if ((string) $contact->name === $name) {
            return ['action' => 'same'] + $row;
        }

        $customer = $contact->customer;
        if ($customer && $customer->name !== $name && self::customerNameIsAutomatic($customer, $contact, (string) $contact->name)) {
            $row['customer_before'] = (string) $customer->name;
            $row['customer_after'] = $name;
        }

        return ['action' => 'rename'] + $row;
    }

    /**
     * The contact this entry is, in this workspace: the number as given, then
     * its other spelling, then the `@lid` alias.
     */
    public function find(Connection $connection, ?string $phone, ?string $lid): ?Contact
    {
        $base = fn () => Contact::query()
            ->where('tenant_id', $connection->tenant_id)
            ->where('is_group', false)
            ->whereIn('channel', [Channel::WhatsappApiway->value, Channel::WhatsappOfficial->value]);

        if ($phone !== null) {
            $variants = PhoneVariants::of($phone);

            $contact = $base()->whereIn('external_id', $variants)->orderBy('id')->get()
                ->sortBy(fn (Contact $contact) => array_search($contact->external_id, $variants, true))
                ->first();

            if ($contact) {
                return $contact;
            }
        }

        return $lid !== null ? $base()->where('lid', $lid)->orderBy('id')->first() : null;
    }

    /** True when the name shown for this contact changed. */
    private function rename(Connection $connection, Contact $contact, string $name): bool
    {
        if (! $contact->mayTakeNameFrom(Contact::NAME_SOURCE_PHONEBOOK)) {
            return false;
        }

        $previous = (string) $contact->name;

        if ($previous === $name) {
            // Same words, but now they are the address book's: a later push
            // name must not take them away.
            if ($contact->name_source !== Contact::NAME_SOURCE_PHONEBOOK) {
                Contact::query()->whereKey($contact->id)->update(['name_source' => Contact::NAME_SOURCE_PHONEBOOK]);
                $contact->setAttribute('name_source', Contact::NAME_SOURCE_PHONEBOOK);
            }

            return false;
        }

        $contact->update(['name' => $name, 'name_source' => Contact::NAME_SOURCE_PHONEBOOK]);

        $this->renameCustomer($connection, $contact, $previous, $name);
        $this->tellTheInbox($contact);

        return true;
    }

    /**
     * The CRM shows the customer's name, not the contact's: without this an
     * existing customer would keep the push name the address book replaced.
     */
    private function renameCustomer(Connection $connection, Contact $contact, string $previous, string $name): void
    {
        try {
            $customer = $this->resolver->attach($contact);

            if (! $customer || $customer->name === $name || ! self::customerNameIsAutomatic($customer, $contact, $previous)) {
                return;
            }

            $before = $customer->name;
            $customer->forceFill(['name' => $name])->save();

            CrmTimeline::record($customer, CrmTimeline::UPDATED, data: [
                'changes' => ['name' => ['from' => $before, 'to' => $name]],
                'phonebook' => $connection->name,
            ]);
        } catch (Throwable $e) {
            Log::warning('PhoneBookContacts: customer not renamed', [
                'contact_id' => $contact->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Whether the customer's name is one the platform gave it rather than one
     * a person typed: the contact's previous name, or a number. A customer
     * renamed in the CRM locks its contacts (CustomerService::applyNameToContacts),
     * so that case never reaches here; this catches the customer that was
     * created by hand and only later linked to the contact.
     */
    public static function customerNameIsAutomatic(Customer $customer, Contact $contact, string $previousContactName): bool
    {
        $current = trim((string) $customer->name);

        if ($current === '' || $current === trim($previousContactName)) {
            return true;
        }

        if (preg_match('/^[\d\s+()\-.]+$/', $current) === 1) {
            return true;
        }

        return in_array($current, PhoneVariants::of((string) $contact->external_id), true);
    }

    /**
     * A rename changes no conversation row, and the inbox syncs by
     * conversations.updated_at — the same bump CustomerService does.
     */
    private function tellTheInbox(Contact $contact): void
    {
        Conversation::query()->where('contact_id', $contact->id)->update(['updated_at' => now()]);

        try {
            Conversation::with(['contact', 'connection'])
                ->where('contact_id', $contact->id)
                ->whereIn('status', [Status::Active, Status::Pending, Status::AiHandling])
                ->get()
                ->each(fn (Conversation $conversation) => broadcast(new ConversationUpdated($conversation)));
        } catch (Throwable $e) {
            Log::warning('PhoneBookContacts: rename not broadcast', [
                'contact_id' => $contact->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function rememberLid(Contact $contact, ?string $lid): void
    {
        if ($lid !== null && $contact->lid !== $lid) {
            $contact->update(['lid' => $lid]);
        }
    }

    /** The address-book name, or null when it is not a name (empty, a number). */
    public static function usableName(?string $name): ?string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) $name));

        if ($name === '' || preg_match('/^[\d\s+()\-.]+$/', $name) === 1) {
            return null;
        }

        return mb_substr($name, 0, self::MAX_NAME_LENGTH);
    }

    private static function usablePhone(?string $phone): ?string
    {
        $phone = preg_replace('/\D+/', '', (string) $phone) ?? '';

        return preg_match('/^\d{6,20}$/', $phone) === 1 ? $phone : null;
    }
}
