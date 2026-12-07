<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A lead is the business itself, and leads are organised into groups.
 *
 * The CRM had a Companies page beside Leads; for the workspaces using it a
 * lead already *is* a company, so the two pages said the same thing twice.
 * The Companies page goes away and leads take what it held:
 *
 *  - `crm_lead_groups`: a group of leads (a chain and its branches, a
 *    region, a fair's visitors). A lead is in at most one group.
 *  - `crm_leads` gains the business details a company had (tax id, website,
 *    e-mail, phone, address, industry) and its own custom fields.
 *
 * Existing data is converted, not dropped:
 *  - every company that has at least one customer becomes a group with the
 *    same name and person in charge (`company_id` remembers where it came
 *    from). A company nobody works for — most were names from spreadsheet
 *    imports — would only be an empty group, so it is left out;
 *  - each lead whose customer worked for a company joins that group and
 *    takes the company's details where its own are empty;
 *  - the workspace's company custom fields become lead custom fields.
 *
 * ⚠️ The `companies` table and `customers.company_id` / `crm_deals.company_id`
 * are kept untouched — nothing reads them in the dashboard any more, but the
 * data stays recoverable.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crm_lead_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->foreignId('owner_user_id')->nullable()->constrained('users')->nullOnDelete();
            // The company this group was converted from, if any.
            $table->unsignedBigInteger('company_id')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'name']);
        });

        Schema::table('crm_leads', function (Blueprint $table) {
            $table->foreignId('group_id')->nullable()->after('customer_id')->constrained('crm_lead_groups')->nullOnDelete();
            // CNPJ in Brazil, NPWP in Indonesia: whatever the business is registered under.
            $table->string('tax_id', 32)->nullable()->after('description');
            $table->string('website')->nullable()->after('tax_id');
            $table->string('email')->nullable()->after('website');
            $table->string('phone', 32)->nullable()->after('email');
            $table->text('address')->nullable()->after('phone');
            $table->string('industry')->nullable()->after('address');
            $table->json('custom_fields')->nullable()->after('industry');
        });

        Schema::table('prospects', function (Blueprint $table) {
            $table->unsignedBigInteger('lead_id')->nullable()->after('customer_id');
        });

        $this->convertCompanies();

        DB::table('crm_custom_fields')->where('entity', 'company')->update(['entity' => 'lead']);

        $this->renameScoringCriterion('has_company', 'in_group');
    }

    /**
     * Lead scoring's "has a company" becomes "is in a group": the same leads
     * match, since a lead joined the group of its customer's company.
     */
    private function renameScoringCriterion(string $from, string $to): void
    {
        DB::table('tenants')->whereNotNull('crm_lead_scoring')->orderBy('id')->each(function ($tenant) use ($from, $to) {
            $config = json_decode((string) $tenant->crm_lead_scoring, true);

            if (! is_array($config) || ! is_array($config['rules'] ?? null)) {
                return;
            }

            $changed = false;
            foreach ($config['rules'] as &$rule) {
                if (($rule['criterion'] ?? null) === $from) {
                    $rule['criterion'] = $to;
                    $changed = true;
                }
            }
            unset($rule);

            if ($changed) {
                DB::table('tenants')->where('id', $tenant->id)->update(['crm_lead_scoring' => json_encode($config)]);
            }
        });
    }

    private function convertCompanies(): void
    {
        DB::table('companies')
            ->whereExists(fn ($q) => $q->from('customers')->whereColumn('customers.company_id', 'companies.id'))
            ->orderBy('id')
            ->chunkById(500, function ($companies) {
                foreach ($companies as $company) {
                    $groupId = DB::table('crm_lead_groups')->insertGetId([
                        'tenant_id' => $company->tenant_id,
                        'name' => $company->name,
                        'owner_user_id' => $company->owner_user_id,
                        'company_id' => $company->id,
                        'created_at' => $company->created_at,
                        'updated_at' => $company->updated_at,
                    ]);

                    $leads = DB::table('crm_leads')
                        ->join('customers', 'customers.id', '=', 'crm_leads.customer_id')
                        ->where('customers.company_id', $company->id)
                        ->whereNull('crm_leads.group_id')
                        ->select('crm_leads.*')
                        ->get();

                    foreach ($leads as $lead) {
                        $fill = ['group_id' => $groupId];

                        foreach (['website', 'email', 'phone', 'address', 'industry', 'custom_fields'] as $field) {
                            if ($lead->{$field} === null && $company->{$field} !== null) {
                                $fill[$field] = $company->{$field};
                            }
                        }

                        // Without touching updated_at: nobody changed these leads.
                        DB::table('crm_leads')->where('id', $lead->id)->update($fill);
                    }
                }
            });
    }

    public function down(): void
    {
        $this->renameScoringCriterion('in_group', 'has_company');

        DB::table('crm_custom_fields')->where('entity', 'lead')->update(['entity' => 'company']);

        Schema::table('prospects', function (Blueprint $table) {
            $table->dropColumn('lead_id');
        });

        Schema::table('crm_leads', function (Blueprint $table) {
            $table->dropConstrainedForeignId('group_id');
            $table->dropColumn(['tax_id', 'website', 'email', 'phone', 'address', 'industry', 'custom_fields']);
        });

        Schema::dropIfExists('crm_lead_groups');
    }
};
