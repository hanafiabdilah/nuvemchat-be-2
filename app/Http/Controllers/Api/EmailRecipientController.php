<?php

namespace App\Http\Controllers\Api;

use App\Enums\Broadcast\AddressType;
use App\Enums\Connection\Channel;
use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\Customer;
use App\Models\User;
use App\Services\Billing\SubscriptionGate;
use Illuminate\Http\Request;

/**
 * Who the "To" box of the e-mail composer can suggest: CRM customers with an
 * address on file, and the people this workspace has already e-mailed.
 *
 * The CRM side is the reason this exists. A customer's address lived on their
 * record and nowhere a mail could be sent from, so presenting the business to
 * a lead meant copying the address by hand. Both sources keep their own
 * visibility rules (Customer::visibleTo / Contact::visibleTo): an agent who
 * cannot open a customer's page does not find their address here either.
 *
 * One row per address. A customer and the e-mail contact for the same address
 * are the same person, and the customer row wins — it carries the name someone
 * typed, where the contact often carries only the address itself.
 */
class EmailRecipientController extends Controller
{
    private const LIMIT = 20;

    public function index(Request $request)
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:255']]);
        $user = $request->user();
        $term = trim((string) ($data['q'] ?? ''));
        $like = '%'.addcslashes($term, '%_\\').'%';

        $rows = [];

        if ($this->seesCustomers($user)) {
            $customers = Customer::query()
                ->visibleTo($user)
                ->whereNotNull('customers.email')
                ->where('customers.email', '<>', '')
                ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w
                    ->where('customers.name', 'like', $like)
                    ->orWhere('customers.email', 'like', $like)))
                ->with('company:id,name')
                ->orderBy('customers.name')
                ->limit(self::LIMIT)
                ->get(['customers.id', 'customers.name', 'customers.email', 'customers.company_id']);

            foreach ($customers as $customer) {
                $this->add($rows, (string) $customer->email, $customer->name, $customer->id, $customer->company?->name);
            }
        }

        $contacts = Contact::query()
            ->visibleTo($user)
            ->where('contacts.channel', Channel::Email)
            ->where('contacts.is_group', false)
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('contacts.name', 'like', $like)
                ->orWhere('contacts.external_id', 'like', $like)))
            ->orderBy('contacts.name')
            ->limit(self::LIMIT)
            ->get(['contacts.id', 'contacts.name', 'contacts.external_id', 'contacts.customer_id']);

        foreach ($contacts as $contact) {
            $address = (string) $contact->external_id;
            // A contact named after its own address has no name worth showing.
            $name = strcasecmp((string) $contact->name, $address) === 0 ? null : $contact->name;
            $this->add($rows, $address, $name, $contact->customer_id);
        }

        return response()->json(['data' => array_slice(array_values($rows), 0, self::LIMIT)]);
    }

    /** @param  array<string, array<string, mixed>>  $rows */
    private function add(array &$rows, string $address, ?string $name, ?int $customerId, ?string $company = null): void
    {
        $email = AddressType::Email->normalize($address);

        if (! AddressType::Email->isValid($email) || isset($rows[$email])) {
            return;
        }

        $rows[$email] = [
            'email' => $email,
            'name' => $name ?: null,
            'customer_id' => $customerId,
            'company' => $company,
        ];
    }

    /** Customers are the `crm` plan feature and their own permission, like their pages. */
    private function seesCustomers(User $user): bool
    {
        if (! $user->can('customers.view')) {
            return false;
        }

        return ! config('services.billing.enforce')
            || app(SubscriptionGate::class)->feature($user->tenant, 'crm');
    }
}
