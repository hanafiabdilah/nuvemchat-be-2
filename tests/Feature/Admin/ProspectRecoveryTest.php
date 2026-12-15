<?php

use App\Enums\Billing\PaymentMethod;
use App\Enums\Billing\SubscriptionStatus;
use App\Enums\Customer\CustomerCategory;
use App\Enums\Customer\ProspectStatus;
use App\Jobs\SendWhatsappMessageJob;
use App\Models\Admin;
use App\Models\Connection;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Invoice;
use App\Models\Message;
use App\Models\ProspectRecovery;
use App\Models\Setting;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Models\VirtualNumber;
use App\Models\WhatsappMessageLog;
use App\Services\Customers\Prospects;
use App\Services\Notification\NotificationConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Noon in São Paulo: inside the hours the automatic message goes out in.
    Carbon::setTestNow('2026-12-15 15:00:00');
    Setting::set(NotificationConfig::KEY_ENABLED, '1');
    Setting::set(NotificationConfig::KEY_PINGLY_API_KEY, 'pk_test');
    Setting::set(NotificationConfig::KEY_PINGLY_CONNECTION_ID, 'conn_test');
    Bus::fake([SendWhatsappMessageJob::class]);
});

afterEach(fn () => Carbon::setTestNow());

function prospectAdmin(): Admin
{
    $role = Role::findOrCreate('prospect-tester', 'web');
    $role->forceFill(['is_platform' => true])->save();
    $role->syncPermissions([Permission::findOrCreate('bo.prospects.manage', 'web')]);

    $admin = Admin::factory()->create();
    $admin->assignRole($role);

    return $admin;
}

function prospectTenant(int $hoursOld = 26, array $owner = []): Tenant
{
    $user = User::factory()->create($owner + [
        'name' => 'Ana', 'whatsapp_number' => '55119'.fake()->unique()->numerify('########'), 'whatsapp_verified_at' => now(),
    ]);
    $tenant = Tenant::create(['user_id' => $user->id]);
    $tenant->forceFill(['created_at' => now()->subHours($hoursOld)])->saveQuietly();
    $user->forceFill(['tenant_id' => $tenant->id])->save();

    return $tenant;
}

function prospectPlan(Tenant $tenant, SubscriptionStatus $status, ?string $invoice = null): void
{
    $subscription = Subscription::create([
        'tenant_id' => $tenant->id, 'status' => $status, 'payment_method' => PaymentMethod::Pix, 'price_cents' => 9900, 'currency' => 'BRL',
    ]);
    $tenant->forceFill(['current_subscription_id' => $subscription->id])->save();

    if ($invoice) {
        Invoice::create([
            'tenant_id' => $tenant->id, 'subscription_id' => $subscription->id, 'purpose' => 'subscription', 'status' => $invoice,
            'payment_method' => 'pix', 'amount_cents' => 9900, 'currency' => 'BRL', 'paid_at' => $invoice === 'paid' ? now() : null,
        ]);
    }
}

it('counts as prospects only people who never activated anything, a day later', function () {
    $plain = prospectTenant();
    $abandoned = prospectTenant();
    prospectPlan($abandoned, SubscriptionStatus::PastDue, 'pending');

    prospectTenant(hoursOld: 23);
    prospectPlan(prospectTenant(), SubscriptionStatus::Active);
    prospectPlan(prospectTenant(), SubscriptionStatus::Suspended, 'paid');
    prospectTenant()->forceFill(['category' => CustomerCategory::Courtesy])->save();
    VirtualNumber::forceCreate([
        'tenant_id' => prospectTenant()->id, 'app' => 'whatsapp', 'ddd' => '11', 'status' => 'active', 'price_cents' => 100, 'cost_cents' => 50, 'currency' => 'BRL',
    ]);

    expect(app(Prospects::class)->open()->pluck('id')->all())->toEqualCanonicalizing([$plain->id, $abandoned->id]);
});

it('writes once to each person, in their language, with a single attempt', function () {
    $tenant = prospectTenant();

    $this->artisan('prospects:send-recovery')->assertSuccessful();
    $this->artisan('prospects:send-recovery')->assertSuccessful();

    Bus::assertDispatchedTimes(SendWhatsappMessageJob::class, 1);
    Bus::assertDispatched(SendWhatsappMessageJob::class, fn ($job) => $job->to === $tenant->user->whatsapp_number
        && $job->type === 'notification:prospect_recovery'
        && str_contains($job->message, 'Olá Ana')
        && $job->tries === 1);
});

it('does not write to people it should leave alone', function () {
    prospectTenant(hoursOld: 80);                                          // signed up too long ago
    prospectTenant(owner: ['whatsapp_verified_at' => null]);               // number never confirmed
    ProspectRecovery::create(['tenant_id' => prospectTenant()->id, 'auto_message' => false]);
    ProspectRecovery::create(['tenant_id' => prospectTenant()->id, 'status' => ProspectStatus::Contacted]);

    $this->artisan('prospects:send-recovery')->assertSuccessful();

    Bus::assertNotDispatched(SendWhatsappMessageJob::class);
});

it('waits for the morning of the customer', function () {
    Carbon::setTestNow('2026-12-15 05:00:00'); // 02:00 in São Paulo
    prospectTenant();
    $this->artisan('prospects:send-recovery');
    Bus::assertNotDispatched(SendWhatsappMessageJob::class);

    Carbon::setTestNow('2026-12-15 11:30:00'); // 08:30
    $this->artisan('prospects:send-recovery');
    Bus::assertDispatchedTimes(SendWhatsappMessageJob::class, 1);
});

it('keeps owing the message while notifications are off', function () {
    Setting::set(NotificationConfig::KEY_ENABLED, '0');
    $tenant = prospectTenant();

    $this->artisan('prospects:send-recovery');
    Bus::assertNotDispatched(SendWhatsappMessageJob::class);
    expect($tenant->prospectRecovery->messaged_at)->toBeNull();

    Setting::set(NotificationConfig::KEY_ENABLED, '1');
    $this->artisan('prospects:send-recovery');
    Bus::assertDispatchedTimes(SendWhatsappMessageJob::class, 1);
});

it('lets a person follow a prospect up until it is recovered or lost', function () {
    $tenant = prospectTenant(hoursOld: 500);
    $admin = prospectAdmin();
    $this->actingAs($admin, 'sanctum');

    $this->postJson("/api/admin/prospects/{$tenant->id}/message")
        ->assertOk()
        ->assertJsonPath('data.status', 'contacted')
        ->assertJsonPath('data.admin.id', $admin->id);
    Bus::assertDispatchedTimes(SendWhatsappMessageJob::class, 1);
    $this->postJson("/api/admin/prospects/{$tenant->id}/message")->assertStatus(409);

    $this->putJson("/api/admin/prospects/{$tenant->id}", ['status' => 'lost', 'note' => 'Achou caro'])
        ->assertOk()->assertJsonPath('data.note', 'Achou caro');
    $this->getJson('/api/admin/prospects?tab=lost')->assertJsonPath('meta.total', 1);
    $this->getJson('/api/admin/prospects')->assertJsonPath('meta.total', 0);

    prospectPlan($tenant, SubscriptionStatus::Active, 'paid');
    $this->getJson('/api/admin/prospects/summary')->assertJsonPath('data.counts', ['open' => 0, 'recovered' => 1, 'lost' => 0]);
    $this->getJson('/api/admin/prospects?tab=recovered')->assertJsonPath('data.0.id', $tenant->id);
    $this->postJson("/api/admin/prospects/{$tenant->id}/message")->assertStatus(422)->assertJsonPath('code', 'not_a_prospect');
});

it('does not claim customers it never wrote to as recovered', function () {
    $tenant = prospectTenant();
    ProspectRecovery::create(['tenant_id' => $tenant->id, 'auto_message' => false]);
    prospectPlan($tenant, SubscriptionStatus::Active, 'paid');

    expect(app(Prospects::class)->recovered()->count())->toBe(0);
});

it('links each prospect to their thread in the team inbox and says whether they answered', function () {
    $team = prospectTenant(hoursOld: 1);
    $connection = Connection::create([
        'tenant_id' => $team->id, 'name' => 'Pingly', 'channel' => 'whatsapp_proxyhub', 'status' => 'active', 'color' => '#000000', 'credentials' => [],
    ]);
    Setting::set(NotificationConfig::KEY_PINGLY_CONNECTION_ID, $connection->public_id);

    $tenant = prospectTenant(owner: ['whatsapp_number' => '5511987654321']);
    ProspectRecovery::create(['tenant_id' => $tenant->id, 'messaged_at' => now()->subHour()]);
    WhatsappMessageLog::record('pingly', '5511987654321', 'notification:prospect_recovery', 'x', 'sent', null, $tenant->user_id);

    // WhatsApp knows this number without the ninth digit.
    $contact = Contact::create(['tenant_id' => $team->id, 'external_id' => '551187654321', 'name' => 'Ana', 'channel' => 'whatsapp_proxyhub']);
    $conversation = Conversation::create([
        'connection_id' => $connection->id, 'contact_id' => $contact->id, 'external_id' => $contact->external_id, 'status' => 'pending',
    ]);

    $this->actingAs(prospectAdmin(), 'sanctum');
    $row = fn () => $this->getJson('/api/admin/prospects')->assertOk()->assertJsonPath('meta.total', 1)->json('data.0');

    expect($row()['conversation_url'])->toEndWith("/conversations?conversation={$conversation->id}")
        ->and($row()['replied_at'])->toBeNull()
        ->and($row()['message']['status'])->toBe('sent');

    Message::create([
        'conversation_id' => $conversation->id, 'sender_type' => 'incoming', 'message_type' => 'text', 'body' => 'quero sim', 'sent_at' => now(),
    ]);
    expect($row()['replied_at'])->not->toBeNull()
        ->and(json_encode($row()))->not->toContain('quero sim');
});

it('is closed to admins without the permission', function () {
    $this->actingAs(Admin::factory()->create(), 'sanctum');
    $this->getJson('/api/admin/prospects')->assertForbidden();
});
