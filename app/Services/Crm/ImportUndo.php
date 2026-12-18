<?php

namespace App\Services\Crm;

use App\Enums\Crm\ActivityType;
use App\Models\AuditLog;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\CrmActivity;
use App\Models\CrmImportBatch;
use App\Models\CrmTask;
use App\Models\Customer;
use App\Models\Deal;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Take back what one spreadsheet import created.
 *
 * Only what the import *created* (the records carrying its batch): what it
 * updated in records that were already here cannot be taken back — the old
 * values were never kept — and the history says so.
 *
 * A created record the team has since used stays, and is counted with the
 * reason, because deleting it would throw that work away with the mistake:
 *
 *  - `talked`  — a channel contact of theirs has a conversation, or the lead
 *                is tied to one;
 *  - `sales`   — a deal, or (for a customer) a lead the import did not make;
 *  - `tasks`   — a follow-up task about them;
 *  - `notes`   — a note, call, meeting or e-mail logged by a person.
 *
 * Status changes and automatic timeline entries do not count: a wrong import
 * is usually noticed after somebody started going through it.
 *
 * ⚠️ A channel contact with no conversation does not count either, and that is
 * most of them: an API Way number syncs the phone's address book, and every
 * saved number becomes a channel contact linked to the customer with that
 * phone. Such a customer is deleted, and its channel contacts are linked again
 * the normal way (CustomerResolver), which gives the person a plain customer
 * from the address book — what they would have had if the file had never been
 * imported. Left unlinked, the hourly `crm:link-contacts` would do the same an
 * hour later; doing it here keeps the count the dialog showed honest.
 */
class ImportUndo
{
    public const REASONS = ['talked', 'sales', 'tasks', 'notes'];

    public function __construct(
        private readonly CustomerService $customers,
        private readonly LeadService $leads,
        private readonly CustomerResolver $resolver,
    ) {}

    /**
     * What undoing would do, written nowhere.
     *
     * @return array{delete: array{customers: int, leads: int}, skipped: array<string, int>, remaining: int, relinked: int}
     */
    public function preview(CrmImportBatch $batch): array
    {
        $plan = $this->plan($batch);

        return [
            'delete' => ['customers' => $plan['customers']->count(), 'leads' => $plan['leads']->count()],
            'skipped' => $plan['skipped'],
            'remaining' => $plan['remaining'],
            // Deleted customers who come back as a plain customer of a channel
            // contact (a number saved on the connected phone).
            'relinked' => $this->withContacts($plan['customers']->pluck('id')->all()),
        ];
    }

    /**
     * Delete what the plan allows, and record what was done on the batch.
     *
     * @return array{deleted: array{customers: int, leads: int}, skipped: array<string, int>, relinked: int}
     */
    public function undo(CrmImportBatch $batch, User $actor): array
    {
        // One undo of one batch at a time: two clicks would each read the same
        // plan and the second would fail halfway on rows the first removed.
        $lock = Cache::lock("crm-import-undo:{$batch->id}", 300);

        if (! $lock->get()) {
            throw ValidationException::withMessages(['batch' => __('crm.import.undo.busy')]);
        }

        try {
            $batch->refresh();

            if ($batch->undone_at !== null) {
                throw ValidationException::withMessages(['batch' => __('crm.import.undo.already')]);
            }

            $plan = $this->plan($batch);
            $deleted = ['customers' => 0, 'leads' => 0];
            $skipped = $plan['skipped'];
            $unlinked = [];
            $relinked = 0;

            CrmNotifier::batch(function () use ($plan, $actor, &$deleted, &$skipped, &$unlinked, &$relinked) {
                foreach ($plan['leads'] as $lead) {
                    $this->leads->delete($lead, $actor);
                    $deleted['leads']++;
                }

                foreach ($plan['customers'] as $customer) {
                    try {
                        $contacts = DB::transaction(function () use ($customer) {
                            // Checked again against the rows as they are now: a
                            // conversation may have started since the dialog.
                            $contacts = Contact::query()->where('customer_id', $customer->id)->pluck('id')->all();

                            if ($contacts !== [] && Conversation::query()->whereIn('contact_id', $contacts)->exists()) {
                                throw ValidationException::withMessages(['customer' => 'talked']);
                            }

                            // Their address-book contacts are let go first: the
                            // service refuses a customer who still has one.
                            if ($contacts !== []) {
                                Contact::query()->whereIn('id', $contacts)->update(['customer_id' => null]);
                            }

                            $this->customers->delete($customer->refresh());

                            return $contacts;
                        });

                        // Counted only once the delete is committed.
                        $deleted['customers']++;

                        if ($contacts !== []) {
                            array_push($unlinked, ...$contacts);
                            $relinked++;
                        }
                    } catch (ValidationException $e) {
                        $skipped[array_key_exists('customer', $e->errors()) && $e->errors()['customer'] === ['talked'] ? 'talked' : 'sales']++;
                    }
                }
            });

            // After every deletion, so a contact is never matched back to a
            // customer this undo is about to delete.
            foreach (array_chunk($unlinked, 500) as $chunk) {
                Contact::query()->whereIn('id', $chunk)->whereNull('customer_id')->get()
                    ->each(fn (Contact $contact) => $this->resolver->attach($contact));
            }

            $result = ['deleted' => $deleted, 'skipped' => $skipped, 'relinked' => $relinked];

            $batch->update([
                'undone_at' => now(),
                'undone_by_user_id' => $actor->id,
                'undo_result' => $result,
            ]);

            AuditLog::record('crm.import.undone', 'Undid a CRM import', [
                'tenant_id' => $batch->tenant_id,
                'batch_id' => $batch->id,
                'kind' => $batch->kind,
                ...$result,
            ], $actor);

            Log::info('CRM import undone', ['batch_id' => $batch->id, 'tenant_id' => $batch->tenant_id, 'actor_id' => $actor->id, ...$result]);

            return $result;
        } finally {
            $lock->release();
        }
    }

    /**
     * Which created records go, and why the others stay.
     *
     * @return array{customers: Collection<int, Customer>, leads: Collection<int, Lead>, skipped: array<string, int>, remaining: int}
     */
    private function plan(CrmImportBatch $batch): array
    {
        $skipped = array_fill_keys(self::REASONS, 0);

        $leads = Lead::query()
            ->where('tenant_id', $batch->tenant_id)
            ->where('import_batch_id', $batch->id)
            ->get();

        $leadsToDelete = collect();

        if ($leads->isNotEmpty()) {
            $blocked = $this->usedLeads($leads);

            foreach ($leads as $lead) {
                if ($reason = $blocked[$lead->id] ?? null) {
                    $skipped[$reason]++;
                } else {
                    $leadsToDelete->push($lead);
                }
            }
        }

        $customers = Customer::query()
            ->where('tenant_id', $batch->tenant_id)
            ->where('import_batch_id', $batch->id)
            ->get();

        $customersToDelete = collect();

        if ($customers->isNotEmpty()) {
            // A lead this undo removes does not keep its customer: both came
            // from the same row.
            $blocked = $this->usedCustomers($customers, $leadsToDelete->pluck('id')->all());

            foreach ($customers as $customer) {
                if ($reason = $blocked[$customer->id] ?? null) {
                    // For a leads import the row is already counted by its lead.
                    if ($batch->kind === CrmImportBatch::KIND_CUSTOMERS) {
                        $skipped[$reason]++;
                    }
                } else {
                    $customersToDelete->push($customer);
                }
            }
        }

        return [
            'customers' => $customersToDelete,
            'leads' => $leadsToDelete,
            'skipped' => $skipped,
            'remaining' => $batch->kind === CrmImportBatch::KIND_LEADS ? $leads->count() : $customers->count(),
        ];
    }

    /**
     * Leads the team has used, by id, with the first reason that applies.
     *
     * @param  Collection<int, Lead>  $leads
     * @return array<int, string>
     */
    private function usedLeads(Collection $leads): array
    {
        $ids = $leads->pluck('id')->all();
        $morph = (new Lead)->getMorphClass();
        $reasons = [];

        foreach ($leads as $lead) {
            if ($lead->conversation_id !== null) {
                $reasons[$lead->id] = 'talked';
            } elseif ($lead->converted_deal_id !== null) {
                $reasons[$lead->id] = 'sales';
            }
        }

        foreach ($this->chunked($ids, fn ($chunk) => Deal::query()->whereIn('lead_id', $chunk)->pluck('lead_id')) as $id) {
            $reasons[$id] ??= 'sales';
        }

        foreach ($this->chunked($ids, fn ($chunk) => CrmTask::query()->where('subject_type', $morph)->whereIn('subject_id', $chunk)->pluck('subject_id')) as $id) {
            $reasons[$id] ??= 'tasks';
        }

        foreach ($this->chunked($ids, fn ($chunk) => CrmActivity::query()->where('subject_type', $morph)->whereIn('subject_id', $chunk)
            ->whereIn('type', ActivityType::values())->pluck('subject_id')) as $id) {
            $reasons[$id] ??= 'notes';
        }

        return $reasons;
    }

    /**
     * Customers the team has used, by id, with the first reason that applies.
     *
     * @param  Collection<int, Customer>  $customers
     * @param  list<int>  $leadsGoing  leads this undo deletes — they do not count
     * @return array<int, string>
     */
    private function usedCustomers(Collection $customers, array $leadsGoing): array
    {
        $ids = $customers->pluck('id')->all();
        $morph = (new Customer)->getMorphClass();
        $reasons = [];

        // A conversation, not just a channel contact: most linked contacts are
        // numbers saved on the connected phone that nobody has written to.
        foreach ($this->chunked($ids, fn ($chunk) => Contact::query()->whereIn('customer_id', $chunk)
            ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('conversations')->whereColumn('conversations.contact_id', 'contacts.id'))
            ->pluck('customer_id')) as $id) {
            $reasons[$id] ??= 'talked';
        }

        foreach ($this->chunked($ids, fn ($chunk) => Lead::query()->whereIn('customer_id', $chunk)
            ->when($leadsGoing !== [], fn ($q) => $q->whereNotIn('id', $leadsGoing))->pluck('customer_id')) as $id) {
            $reasons[$id] ??= 'sales';
        }

        foreach ($this->chunked($ids, fn ($chunk) => Deal::query()->whereIn('customer_id', $chunk)->pluck('customer_id')) as $id) {
            $reasons[$id] ??= 'sales';
        }

        foreach ($this->chunked($ids, fn ($chunk) => CrmTask::query()
            ->where(fn ($q) => $q->whereIn('customer_id', $chunk)->orWhere(fn ($q) => $q->where('subject_type', $morph)->whereIn('subject_id', $chunk)))
            ->get(['customer_id', 'subject_type', 'subject_id'])
            ->map(fn ($task) => $task->subject_type === $morph ? $task->subject_id : $task->customer_id)) as $id) {
            $reasons[$id] ??= 'tasks';
        }

        foreach ($this->chunked($ids, fn ($chunk) => CrmActivity::query()
            ->whereIn('type', ActivityType::values())
            ->where(fn ($q) => $q->whereIn('customer_id', $chunk)->orWhere(fn ($q) => $q->where('subject_type', $morph)->whereIn('subject_id', $chunk)))
            ->get(['customer_id', 'subject_type', 'subject_id'])
            ->map(fn ($activity) => $activity->subject_type === $morph ? $activity->subject_id : $activity->customer_id)) as $id) {
            $reasons[$id] ??= 'notes';
        }

        return $reasons;
    }

    /**
     * How many of these customers have a channel contact.
     *
     * @param  list<int>  $ids
     */
    private function withContacts(array $ids): int
    {
        return count(array_unique($this->chunked($ids, fn ($chunk) => Contact::query()->whereIn('customer_id', $chunk)->pluck('customer_id'))));
    }

    /**
     * Run a lookup over the ids in chunks a WHERE IN can hold.
     *
     * @param  list<int>  $ids
     * @param  callable(list<int>): iterable<int|null>  $lookup
     * @return list<int>
     */
    private function chunked(array $ids, callable $lookup): array
    {
        $found = [];

        foreach (array_chunk($ids, 500) as $chunk) {
            foreach ($lookup($chunk) as $id) {
                if ($id !== null) {
                    $found[] = (int) $id;
                }
            }
        }

        return $found;
    }
}
