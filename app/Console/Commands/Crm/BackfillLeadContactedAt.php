<?php

namespace App\Console\Commands\Crm;

use App\Services\Crm\CrmTimeline;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Fill `crm_leads.contacted_at` for leads marked Contacted before the column
 * existed, from their timeline: the last "status → contacted" entry of each.
 * Leads with no such entry (imported as contacted, created before the
 * timeline) stay empty — there is no moment to show. Only empty columns are
 * written, so running it again changes nothing.
 */
class BackfillLeadContactedAt extends Command
{
    protected $signature = 'crm:backfill-lead-contacted-at {--dry-run : Count what would be filled, write nothing} {--tenant= : One workspace only}';

    protected $description = 'Fill the "last contact" of leads from the status changes in their timeline';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $tenant = $this->option('tenant');

        $marks = DB::table('crm_activities')
            ->where('subject_type', 'lead')
            ->where('type', CrmTimeline::LEAD_STATUS_CHANGED)
            ->where('data->to', 'contacted')
            ->when($tenant, fn ($q) => $q->where('tenant_id', (int) $tenant))
            ->groupBy('subject_id')
            ->selectRaw('subject_id, MAX(occurred_at) as at');

        $rows = DB::table('crm_leads')
            ->joinSub($marks, 'marks', 'marks.subject_id', '=', 'crm_leads.id')
            ->whereNull('crm_leads.contacted_at')
            ->when($tenant, fn ($q) => $q->where('crm_leads.tenant_id', (int) $tenant))
            ->get(['crm_leads.id', 'crm_leads.tenant_id', 'marks.at']);

        $perTenant = $rows->countBy('tenant_id')->sortKeys();

        foreach ($perTenant as $id => $count) {
            $this->line("tenant {$id}: {$count}");
        }

        if (! $dry) {
            foreach ($rows as $row) {
                // Not through the model: updated_at is what "recently changed"
                // means elsewhere, and nothing about the lead changed.
                DB::table('crm_leads')->where('id', $row->id)->update(['contacted_at' => $row->at]);
            }
        }

        $this->info(($dry ? 'Would fill ' : 'Filled ').$rows->count().' leads.');

        return self::SUCCESS;
    }
}
