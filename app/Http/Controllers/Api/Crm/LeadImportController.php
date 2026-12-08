<?php

namespace App\Http\Controllers\Api\Crm;

use App\Services\Crm\LeadImport;
use App\Services\Crm\SpreadsheetImport;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Leads in from a spreadsheet — into a group, when imported from one. */
class LeadImportController extends SpreadsheetImportController
{
    public function __construct(private readonly LeadImport $import) {}

    protected function importer(): SpreadsheetImport
    {
        return $this->import;
    }

    protected function auditAction(): string
    {
        return 'crm.import.leads';
    }

    protected function extraOptions(Request $request): array
    {
        $data = $request->validate([
            'group_id' => ['nullable', 'integer', Rule::exists('crm_lead_groups', 'id')->where('tenant_id', $request->user()->tenant_id)],
        ]);

        return ['group_id' => $data['group_id'] ?? null];
    }
}
