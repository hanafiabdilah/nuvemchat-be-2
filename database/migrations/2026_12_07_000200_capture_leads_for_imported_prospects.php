<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Prospects imported before leads carried the business became a Company and
 * a Customer — and the previous migration turned each such company into a
 * one-business group with no lead in it. What capturing a prospect means now
 * is a lead, status New, so those imports get one: the business details come
 * from the company (as the importer wrote them) and the prospect, and the
 * group made out of the company goes when nothing else is in it.
 *
 * A customer that already has a lead is left alone (someone worked it by
 * hand). Without touching updated_at on anything but the new rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        $prospects = DB::table('prospects')
            ->where('status', 'imported')
            ->whereNull('lead_id')
            ->whereNotNull('customer_id')
            ->orderBy('id')
            ->get();

        foreach ($prospects as $prospect) {
            $customer = DB::table('customers')->where('id', $prospect->customer_id)->first();

            if (! $customer || DB::table('crm_leads')->where('customer_id', $customer->id)->exists()) {
                continue;
            }

            $company = $prospect->company_id ? DB::table('companies')->where('id', $prospect->company_id)->first() : null;
            $at = $prospect->imported_at ?? now();

            $leadId = DB::table('crm_leads')->insertGetId([
                'tenant_id' => $prospect->tenant_id,
                'customer_id' => $customer->id,
                'title' => mb_substr($prospect->name, 0, 255),
                'status' => 'new',
                'score' => 0,
                'source' => 'prospecting',
                'owner_user_id' => $customer->owner_user_id,
                'tax_id' => $prospect->cnpj ?? $prospect->website_cnpj,
                'website' => $company?->website,
                'email' => $company?->email ?? $customer->email,
                'phone' => $company?->phone ?? $customer->phone,
                'address' => $company?->address,
                'industry' => $company?->industry ?? ($prospect->category !== null ? mb_substr($prospect->category, 0, 255) : null),
                'created_at' => $at,
                'updated_at' => $at,
            ]);

            DB::table('prospects')->where('id', $prospect->id)->update(['lead_id' => $leadId]);

            if ($prospect->company_id) {
                $groups = DB::table('crm_lead_groups')->where('company_id', $prospect->company_id)->pluck('id');

                foreach ($groups as $groupId) {
                    if (! DB::table('crm_leads')->where('group_id', $groupId)->exists()) {
                        DB::table('crm_lead_groups')->where('id', $groupId)->delete();
                    }
                }
            }
        }
    }

    public function down(): void
    {
        // The leads stay: they are records people may have worked since.
    }
};
