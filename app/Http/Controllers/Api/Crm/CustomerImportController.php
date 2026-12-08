<?php

namespace App\Http\Controllers\Api\Crm;

use App\Services\Crm\CustomerImport;
use App\Services\Crm\SpreadsheetImport;

/** Customers in from a spreadsheet or an address book (.vcf, Google Contacts CSV). */
class CustomerImportController extends SpreadsheetImportController
{
    public function __construct(private readonly CustomerImport $import) {}

    protected function importer(): SpreadsheetImport
    {
        return $this->import;
    }

    protected function auditAction(): string
    {
        return 'crm.import';
    }
}
