<?php

use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\Setting;
use App\Services\Credits\CreditPricing;
use App\Services\Email\Ses\CampaignEmailPricing;
use App\Services\Prospecting\ProspectingConfig;
use App\Services\VirtualNumbers\ApiwayNumbersConfig;
use App\Services\VirtualNumbers\NumberPricing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * The Pricing page: every per-use selling price under one permission, and the
 * credential screens no longer able to move a price.
 */
uses(RefreshDatabase::class);

function pricingAdmin(array $permissions = ['bo.pricing.manage']): Admin
{
    $role = Role::findOrCreate('pricing-test-'.uniqid(), 'web');
    $role->forceFill(['is_platform' => true])->save();

    foreach ($permissions as $permission) {
        $role->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    $admin = Admin::factory()->create();
    $admin->assignRole($role);

    return $admin;
}

test('the pricing page reads every section in one call', function () {
    $this->actingAs(pricingAdmin(), 'sanctum')
        ->getJson('/api/admin/pricing')
        ->assertOk()
        ->assertJsonStructure(['data' => [
            'base_currency',
            'rates',
            'ai' => ['markup_pct', 'fallback_run_cents', 'usd_rate'],
            'numbers' => ['markup_pct', 'app_prices'],
            'prospecting' => ['price_cents'],
            'email' => ['cost_usd_per_1000', 'attachment_cost_usd_per_gb', 'markup_pct', 'block_size', 'block_price_cents', 'data_block_price_cents'],
        ]]);
});

test('every price takes the pricing permission, not the integrations one', function () {
    $settingsOnly = pricingAdmin(['bo.settings.manage']);

    $this->actingAs($settingsOnly, 'sanctum')->getJson('/api/admin/pricing')->assertForbidden();
    $this->actingAs($settingsOnly, 'sanctum')->putJson('/api/admin/pricing/ai', ['markup_pct' => 10])->assertForbidden();
    $this->actingAs($settingsOnly, 'sanctum')->getJson('/api/admin/pricing/ai-models')->assertForbidden();
});

test('each section saves on its own, and every save is audited', function () {
    $admin = pricingAdmin();

    $this->actingAs($admin, 'sanctum')->putJson('/api/admin/pricing/ai', ['markup_pct' => 55, 'fallback_run_cents' => 7])
        ->assertOk()->assertJsonPath('data.ai.markup_pct', 55);
    $this->actingAs($admin, 'sanctum')->putJson('/api/admin/pricing/numbers', ['markup_pct' => 25, 'app_prices' => ['whatsapp' => 4990]])
        ->assertOk()->assertJsonPath('data.numbers.app_prices.whatsapp', 4990);
    $this->actingAs($admin, 'sanctum')->putJson('/api/admin/pricing/prospecting', ['price_cents' => 35])
        ->assertOk()->assertJsonPath('data.prospecting.price_cents', 35);
    $this->actingAs($admin, 'sanctum')->putJson('/api/admin/pricing/email', ['cost_usd_per_1000' => 0.10, 'markup_pct' => 150])
        ->assertOk()
        ->assertJsonPath('data.email.markup_pct', 150)
        // US$0.10 × 2.5 × R$5.60 = R$1.40
        ->assertJsonPath('data.email.block_price_cents', 140)
        // Attachments: the default US$0.12/GB × 2.5 × R$5.60 = R$1.68
        ->assertJsonPath('data.email.data_block_price_cents', 168);

    expect(CreditPricing::markupPct())->toBe(55.0)
        ->and(CreditPricing::fallbackRunCents())->toBe(7)
        ->and(NumberPricing::markupPct())->toBe(25.0)
        ->and(ProspectingConfig::basePriceCents())->toBe(35)
        ->and(CampaignEmailPricing::markupPct())->toBe(150.0)
        ->and(AuditLog::query()->where('action', 'like', 'pricing.%')->count())->toBe(4);

    // A section saved alone leaves the others where they were.
    $this->actingAs($admin, 'sanctum')->putJson('/api/admin/pricing/numbers', ['markup_pct' => 30])->assertOk();
    expect(NumberPricing::appPrices())->toBe(['whatsapp' => 4990]);
});

test('gallery storage is not priced here: it is a plan add-on', function () {
    $this->actingAs(pricingAdmin(), 'sanctum')
        ->getJson('/api/admin/pricing')
        ->assertOk()
        ->assertJsonMissingPath('data.storage');

    $this->actingAs(pricingAdmin(), 'sanctum')
        ->putJson('/api/admin/pricing/storage', ['price_per_gb_cents' => 250, 'min_rent_gb' => 1, 'max_rent_gb' => 10])
        ->assertNotFound();
});

test('the number catalog comes with our price and margin per app', function () {
    Http::preventStrayRequests();
    Setting::set(ApiwayNumbersConfig::KEY_TOKEN, '12|portal-token');
    Setting::set(NumberPricing::KEY_MARKUP_PCT, '40');
    Setting::set(NumberPricing::KEY_APP_PRICES, json_encode(['telegram' => 2990]));
    cache()->forget('apiway-numbers:catalog');

    Http::fake([
        'portal.apiway.com.br/api/numbers/catalog' => Http::response([
            'apps' => [['id' => 'whatsapp', 'label' => 'WhatsApp'], ['id' => 'telegram', 'label' => 'Telegram']],
            'regions' => ['11' => 'Sao Paulo'],
            'price_cents' => 3290,
            'currency' => 'BRL',
        ]),
    ]);

    $this->actingAs(pricingAdmin(), 'sanctum')
        ->getJson('/api/admin/pricing/numbers/catalog')
        ->assertOk()
        ->assertJsonPath('data.apps.0.price_cents', 4606)
        ->assertJsonPath('data.apps.0.has_override', false)
        // A fixed price below cost shows as a negative margin.
        ->assertJsonPath('data.apps.1.margin_cents', -300)
        ->assertJsonPath('data.apps.1.has_override', true);
});

test('the integration screens no longer move prices', function () {
    Setting::set(ProspectingConfig::KEY_PRICE_CENTS, '20');
    Setting::set(NumberPricing::KEY_MARKUP_PCT, '40');

    $admin = pricingAdmin(['bo.settings.manage']);

    $this->actingAs($admin, 'sanctum')->putJson('/api/admin/settings', [
        'prospecting' => ['price_cents' => 999],
        'apiway_numbers' => ['markup_pct' => 99],
    ])->assertOk();

    expect(ProspectingConfig::basePriceCents())->toBe(20)
        ->and(NumberPricing::markupPct())->toBe(40.0);

    $this->actingAs($admin, 'sanctum')->getJson('/api/admin/settings')
        ->assertOk()
        ->assertJsonMissingPath('data.prospecting.price_cents')
        ->assertJsonMissingPath('data.apiway_numbers.markup_pct');
});
