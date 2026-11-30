<?php

use App\Services\Contact\ContactConnections;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which connections a contact belongs to.
 *
 * `contacts` is keyed by workspace and address, so one row is shared by every
 * connection that person writes to, and until now the only trace of which ones
 * was the conversations. That is not enough to say who may see a contact: a
 * phone book synced from WhatsApp Business, or someone added by hand, belongs
 * to a connection long before there is a conversation on it.
 *
 * Filled from the conversations that already exist. A contact that never had
 * one stays unlinked — where it came from was never written down — and can be
 * given its connection with `contacts:link-connections`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contact_connections', function (Blueprint $table) {
            $table->foreignId('contact_id')->constrained()->cascadeOnDelete();
            $table->foreignId('connection_id')->constrained()->cascadeOnDelete();
            $table->timestamp('created_at')->nullable();

            // Read both ways: "the connections of this contact" (the primary
            // key) and "the contacts of this connection" (the index).
            $table->primary(['contact_id', 'connection_id']);
            $table->index(['connection_id', 'contact_id']);
        });

        ContactConnections::backfill();
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_connections');
    }
};
