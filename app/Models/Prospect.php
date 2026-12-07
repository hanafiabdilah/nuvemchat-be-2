<?php

namespace App\Models;

use App\Enums\Prospecting\CrawlStatus;
use App\Enums\Prospecting\ProspectStatus;
use App\Enums\Prospecting\WhatsappStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A business a search found, merged across sources: one row per business,
 * its branches inside. Contacts carry where each one came from, so the person
 * calling can tell a number the business published from one that only sits
 * in a register.
 */
class Prospect extends Model
{
    protected $fillable = [
        'tenant_id',
        'prospect_search_id',
        'name',
        'legal_name',
        'cnpj_root',
        'cnpj',
        'website_cnpj',
        'category',
        'size',
        'is_mei',
        'address',
        'city',
        'uf',
        'postcode',
        'lat',
        'lng',
        'sources',
        'branches',
        'phones',
        'emails',
        'websites',
        'socials',
        'whatsapps',
        'whatsapp_status',
        'whatsapp_scope',
        'known',
        'status',
        'crawl_status',
        'crawl_error',
        'crawl_pages',
        'crawled_at',
        'company_id',
        'customer_id',
        'lead_id',
        'imported_at',
    ];

    protected $casts = [
        'is_mei' => 'boolean',
        'lat' => 'float',
        'lng' => 'float',
        'sources' => 'array',
        'branches' => 'array',
        'phones' => 'array',
        'emails' => 'array',
        'websites' => 'array',
        'socials' => 'array',
        'whatsapps' => 'array',
        'known' => 'array',
        'crawl_pages' => 'array',
        'status' => ProspectStatus::class,
        'crawl_status' => CrawlStatus::class,
        'whatsapp_status' => WhatsappStatus::class,
        'crawled_at' => 'datetime',
        'imported_at' => 'datetime',
    ];

    public function search(): BelongsTo
    {
        return $this->belongsTo(ProspectSearch::class, 'prospect_search_id');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }
}
