<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per spreadsheet brought into the CRM, and on every customer and lead
 * an import *created* the batch that created it — so a wrong import can be
 * taken back as a whole instead of record by record.
 *
 * `import_batch_id` is a plain indexed column, no foreign key: batches are
 * never deleted (they are the history the undo is read from), and a foreign
 * key on `customers` would make this an ALTER that copies the table.
 * Index names are written out: the generated ones pass SQLite and break the
 * 64-character limit on MySQL.
 *
 * `audit_log_id` ties a batch rebuilt from an older import
 * (`crm:backfill-import-batches`) to the audit row it came from, so running
 * the rebuild twice never makes a second batch.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crm_import_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // customers | leads
            $table->string('kind', 20);
            $table->string('file_name')->nullable();
            $table->unsignedInteger('created_count')->default(0);
            $table->unsignedInteger('updated_count')->default(0);
            $table->unsignedInteger('skipped_count')->default(0);
            // Rebuilt from the audit trail of an import made before batches existed.
            $table->boolean('reconstructed')->default(false);
            $table->unsignedBigInteger('audit_log_id')->nullable()->unique('crm_import_batches_audit_unique');
            $table->timestamp('undone_at')->nullable();
            $table->foreignId('undone_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('undo_result')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'kind', 'created_at'], 'crm_import_batches_tenant_kind_idx');
        });

        Schema::table('customers', function (Blueprint $table) {
            $table->unsignedBigInteger('import_batch_id')->nullable();
            $table->index('import_batch_id', 'customers_import_batch_idx');
        });

        Schema::table('crm_leads', function (Blueprint $table) {
            $table->unsignedBigInteger('import_batch_id')->nullable();
            $table->index('import_batch_id', 'crm_leads_import_batch_idx');
        });
    }

    public function down(): void
    {
        Schema::table('crm_leads', function (Blueprint $table) {
            $table->dropIndex('crm_leads_import_batch_idx');
            $table->dropColumn('import_batch_id');
        });

        Schema::table('customers', function (Blueprint $table) {
            $table->dropIndex('customers_import_batch_idx');
            $table->dropColumn('import_batch_id');
        });

        Schema::dropIfExists('crm_import_batches');
    }
};
