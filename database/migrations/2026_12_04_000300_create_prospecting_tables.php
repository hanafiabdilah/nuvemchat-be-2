<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Prospecting: a search (segment + city, optionally a radius) and the
 * businesses it found, each one already merged across the two sources (the
 * CNPJ register and Overture Maps) and enriched from its own website.
 *
 * A prospect is not a CRM record. It becomes one only when somebody imports
 * it — until then it is a lead list the workspace has not decided about.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('prospect_searches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('query', 120);
            $table->json('cnaes')->nullable();
            $table->boolean('include_secondary')->default(false);
            $table->json('categories')->nullable();
            $table->unsignedInteger('municipality_id');
            $table->string('municipality_name', 120);
            $table->string('uf', 2);
            $table->decimal('center_lat', 10, 7)->nullable();
            $table->decimal('center_lng', 10, 7)->nullable();
            $table->decimal('radius_km', 6, 2)->nullable();
            $table->json('filters')->nullable();
            $table->unsignedInteger('max_results');
            // Paid from the prepaid balance: the search's cap is charged up
            // front (price_cents × max_results), and what the search did not
            // deliver — businesses never found, or ones already in the CRM —
            // is given back when it finishes.
            $table->unsignedBigInteger('price_cents')->default(0);
            $table->string('currency', 3)->nullable();
            $table->unsignedBigInteger('charged_cents')->default(0);
            $table->unsignedBigInteger('refunded_cents')->default(0);
            $table->unsignedInteger('billed_count')->nullable();
            $table->string('status', 20)->default('queued');
            $table->json('stats')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'created_at']);
        });

        Schema::create('prospects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('prospect_search_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('legal_name')->nullable();
            $table->string('cnpj_root', 8)->nullable();
            $table->string('cnpj', 14)->nullable();
            $table->string('website_cnpj', 14)->nullable();
            $table->string('category')->nullable();
            $table->string('size', 40)->nullable();
            $table->boolean('is_mei')->nullable();
            $table->string('address', 500)->nullable();
            $table->string('city', 120)->nullable();
            $table->string('uf', 2)->nullable();
            $table->string('postcode', 12)->nullable();
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->json('sources');
            $table->json('branches')->nullable();
            $table->json('phones')->nullable();
            $table->json('emails')->nullable();
            $table->json('websites')->nullable();
            $table->json('socials')->nullable();
            $table->json('whatsapps')->nullable();
            $table->string('whatsapp_status', 12)->default('none');
            $table->string('whatsapp_scope', 12)->nullable();
            $table->json('known')->nullable();
            $table->string('status', 12)->default('new');
            $table->string('crawl_status', 12)->default('pending');
            $table->string('crawl_error')->nullable();
            $table->json('crawl_pages')->nullable();
            $table->timestamp('crawled_at')->nullable();
            $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('imported_at')->nullable();
            $table->timestamps();

            $table->index(['prospect_search_id', 'status']);
            $table->index(['prospect_search_id', 'crawl_status']);
            $table->index(['tenant_id', 'cnpj_root']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('prospects');
        Schema::dropIfExists('prospect_searches');
    }
};
