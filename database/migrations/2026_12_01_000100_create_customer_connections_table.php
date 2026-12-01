<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The connection a customer was given when they were imported.
 *
 * `contact_connections` says where a person's channel contacts belong, and an
 * imported customer has none until they write in. This is the same fact chosen
 * by the person importing: everyone on that connection sees the customer from
 * the start (App\Services\Access\ContactAccess). Once they write in, the two
 * add up; neither replaces the other.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_connections', function (Blueprint $table) {
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('connection_id')->constrained()->cascadeOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->primary(['customer_id', 'connection_id']);
            $table->index(['connection_id', 'customer_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_connections');
    }
};
