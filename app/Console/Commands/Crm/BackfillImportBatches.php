<?php

namespace App\Console\Commands\Crm;

use App\Models\AuditLog;
use App\Models\CrmActivity;
use App\Models\CrmImportBatch;
use App\Models\Customer;
use App\Models\Lead;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Give the imports made before batches existed a batch, so they can be undone.
 *
 * Each import wrote one audit row when it finished (`crm.import` for customers,
 * `crm.import.leads` for leads): who, which workspace, when, how many created.
 * An import runs inside one request, so what it created sits just before that
 * row. A record belongs to an import when it:
 *
 *  - was created after the previous import of the same workspace finished,
 *    and no earlier than WINDOW_MINUTES before this one did;
 *  - was created by the person who ran the import (its "created" timeline
 *    entry carries them) — which keeps out customers a conversation made;
 *  - does not say it was made by hand (`source` is not `manual`);
 *  - has no batch yet.
 *
 * The audit row says how many were created; the report prints that next to
 * what was found, so the two can be compared before anything is written
 * (`--dry-run`). Fewer found is normal: some were deleted since.
 * Idempotent: a batch remembers the audit row it was rebuilt from.
 */
class BackfillImportBatches extends Command
{
    protected $signature = 'crm:backfill-import-batches
        {--dry-run : Report what would be grouped, write nothing}
        {--tenant= : Only this workspace}';

    protected $description = 'Rebuild import batches for CRM spreadsheet imports made before batches existed';

    /** An import of 2,000 rows finishes in well under this. */
    private const WINDOW_MINUTES = 15;

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $tenant = $this->option('tenant');

        $audits = AuditLog::query()
            ->whereIn('action', ['crm.import', 'crm.import.leads'])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->filter(fn (AuditLog $audit) => isset($audit->metadata['tenant_id'])
                && ($tenant === null || (int) $audit->metadata['tenant_id'] === (int) $tenant));

        $done = CrmImportBatch::query()->whereNotNull('audit_log_id')->pluck('audit_log_id')->flip();
        $previous = [];
        $rows = [];

        foreach ($audits as $audit) {
            $tenantId = (int) $audit->metadata['tenant_id'];
            $finished = CarbonImmutable::parse($audit->created_at);
            $from = $finished->subMinutes(self::WINDOW_MINUTES);

            if (isset($previous[$tenantId]) && $previous[$tenantId]->greaterThan($from)) {
                $from = $previous[$tenantId];
            }

            $previous[$tenantId] = $finished;

            if (isset($done[$audit->id])) {
                continue;
            }

            $kind = $audit->action === 'crm.import.leads' ? CrmImportBatch::KIND_LEADS : CrmImportBatch::KIND_CUSTOMERS;
            $actorId = $audit->actor_type === User::class ? (int) $audit->actor_id : null;

            $leadIds = $kind === CrmImportBatch::KIND_LEADS && $actorId
                ? $this->createdBy(Lead::query(), 'crm_leads', $tenantId, $actorId, $from, $finished)->pluck('crm_leads.id')
                : collect();

            $customerIds = $actorId
                ? $this->createdBy(Customer::query(), 'customers', $tenantId, $actorId, $from, $finished)
                    // A leads import only made the customers of the leads it made.
                    ->when($kind === CrmImportBatch::KIND_LEADS, fn ($q) => $q->whereIn('customers.id',
                        Lead::query()->whereIn('id', $leadIds->all())->select('customer_id')))
                    ->pluck('customers.id')
                : collect();

            $found = $kind === CrmImportBatch::KIND_LEADS ? $leadIds->count() : $customerIds->count();
            $expected = (int) ($audit->metadata['created'] ?? 0);

            $rows[] = [
                $audit->id, $tenantId, $kind, $audit->created_at, $audit->actor_name ?? '-',
                $expected, $found, $found === 0 ? 'nothing left' : ($dry ? 'would group' : 'grouped'),
            ];

            if ($dry || $found === 0) {
                continue;
            }

            DB::transaction(function () use ($audit, $tenantId, $kind, $actorId, $leadIds, $customerIds, $finished) {
                $batch = CrmImportBatch::create([
                    'tenant_id' => $tenantId,
                    'user_id' => User::query()->whereKey($actorId)->exists() ? $actorId : null,
                    'kind' => $kind,
                    'created_count' => (int) ($audit->metadata['created'] ?? 0),
                    'updated_count' => (int) ($audit->metadata['updated'] ?? 0),
                    'skipped_count' => (int) ($audit->metadata['skipped'] ?? 0),
                    'reconstructed' => true,
                    'audit_log_id' => $audit->id,
                ]);

                // Dated as the import, so the history reads in order.
                $batch->forceFill(['created_at' => $finished, 'updated_at' => $finished])->saveQuietly();

                // Without touching updated_at: nothing about these records changed.
                foreach ($customerIds->chunk(500) as $chunk) {
                    DB::table('customers')->whereIn('id', $chunk->all())->update(['import_batch_id' => $batch->id]);
                }

                foreach ($leadIds->chunk(500) as $chunk) {
                    DB::table('crm_leads')->whereIn('id', $chunk->all())->update(['import_batch_id' => $batch->id]);
                }
            });
        }

        if ($rows === []) {
            $this->info('No imports left to group.');

            return self::SUCCESS;
        }

        $this->table(['audit', 'tenant', 'kind', 'finished at', 'by', 'created (audit)', 'found now', 'result'], $rows);

        if ($dry) {
            $this->warn('Dry run: nothing was written.');
        }

        return self::SUCCESS;
    }

    /**
     * Records of one workspace created in the window by this person, not by
     * hand, and not in a batch yet.
     */
    private function createdBy(Builder $query, string $table, int $tenantId, int $actorId, CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        $morph = $query->getModel()->getMorphClass();

        return $query
            ->where("{$table}.tenant_id", $tenantId)
            ->whereNull("{$table}.import_batch_id")
            ->where("{$table}.created_at", '>', $from)
            ->where("{$table}.created_at", '<=', $to)
            ->where(fn ($q) => $q->whereNull("{$table}.source")->orWhere("{$table}.source", '!=', 'manual'))
            ->whereExists(fn ($q) => $q->select(DB::raw(1))
                ->from((new CrmActivity)->getTable())
                ->whereColumn('subject_id', "{$table}.id")
                ->where('subject_type', $morph)
                ->where('type', 'created')
                ->where('user_id', $actorId));
    }
}
