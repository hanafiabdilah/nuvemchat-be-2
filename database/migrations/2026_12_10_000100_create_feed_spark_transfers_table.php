<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Credit carried from a workspace's prepaid balance to one person's Feed Spark
 * account.
 *
 * The debit is already on the credit ledger (reference `feed-spark:{reference}`);
 * this row is what the delivery job and the screen read: whether Feed Spark has
 * confirmed it, refused it (and the debit was given back), or not answered yet.
 * `reference` is the id Feed Spark de-duplicates on, so the job can be repeated
 * for as long as it takes without ever crediting twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('feed_spark_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // The Feed Spark account it went to — kept apart from user_id
            // because the account outlives the Pingly user row.
            $table->string('external_id', 100);
            $table->unsignedBigInteger('amount_cents');
            $table->string('reference', 100)->unique();
            $table->string('status', 20)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('feed_spark_transfer_id', 100)->nullable();
            $table->string('error_code', 60)->nullable();
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'user_id']);
            $table->index(['status', 'last_attempt_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('feed_spark_transfers');
    }
};
