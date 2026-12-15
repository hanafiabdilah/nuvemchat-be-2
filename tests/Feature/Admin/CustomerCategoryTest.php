<?php

use App\Enums\Billing\PaymentMethod;
use App\Enums\Billing\SubscriptionStatus;
use App\Enums\Customer\CustomerCategory;
use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\Connection;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Invoice;
use App\Models\Message;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

/*
 * Courtesy customers use the product like anyone else and are left out of the
 * Back Office's numbers: customers, growth, revenue, conversation volume.
 */

function categoryAdmin(array $permissions): Admin
{
    $role = Role::findOrCreate('category-tester', 'web');
    $role->forceFill(['is_platform' => true])->save();
    $role->syncPermissions(array_map(fn ($p) => Permission::findOrCreate($p, 'web'), $permissions));

    $admin = Admin::factory()->create();
    $admin->assignRole($role);

    return $admin;
}

/** A workspace with one connection, one contact, one answered thread and one paid invoice. */
function categoryTenant(CustomerCategory $category = CustomerCategory::Normal, int $paidCents = 9900): Tenant
{
    $owner = User::factory()->create();
    $tenant = Tenant::create(['user_id' => $owner->id]);
    $tenant->forceFill(['category' => $category])->save();
    $owner->forceFill(['tenant_id' => $tenant->id])->save();

    $connection = Connection::create([
        'tenant_id' => $tenant->id, 'name' => 'WA', 'channel' => 'telegram', 'status' => 'active', 'color' => '#000000', 'credentials' => [],
    ]);
    $contact = Contact::create(['tenant_id' => $tenant->id, 'external_id' => (string) fake()->unique()->randomNumber(9), 'name' => 'C', 'channel' => 'telegram']);
    $conversation = Conversation::create([
        'connection_id' => $connection->id, 'contact_id' => $contact->id, 'external_id' => $contact->external_id, 'status' => 'pending',
    ]);
    Message::create([
        'conversation_id' => $conversation->id, 'sender_type' => 'incoming', 'message_type' => 'text', 'body' => 'oi', 'sent_at' => now(),
    ]);

    $subscription = Subscription::create([
        'tenant_id' => $tenant->id, 'status' => SubscriptionStatus::Active, 'payment_method' => PaymentMethod::Pix,
        'price_cents' => $paidCents, 'currency' => 'BRL',
    ]);
    Invoice::create([
        'tenant_id' => $tenant->id, 'subscription_id' => $subscription->id, 'purpose' => 'subscription', 'status' => 'paid',
        'payment_method' => 'pix', 'amount_cents' => $paidCents, 'currency' => 'BRL', 'paid_at' => now(),
    ]);

    return $tenant;
}

it('leaves courtesy customers out of every business figure', function () {
    categoryTenant();
    $courtesy = categoryTenant(CustomerCategory::Courtesy, 50000);

    $this->actingAs(categoryAdmin(['bo.statistics.view', 'bo.revenue.view', 'bo.conversations.view', 'bo.customers.view']), 'sanctum');

    $stats = $this->getJson('/api/admin/stats')->assertOk()->json('data');
    expect($stats)->toMatchArray(['customers' => 1, 'courtesy' => 1, 'users' => 1, 'connections' => 1, 'conversations' => 1, 'contacts' => 1])
        ->and(end($stats['growth']['customers'])['total'])->toBe(1)
        ->and(end($stats['growth']['conversations'])['total'])->toBe(1);

    $analytics = $this->getJson('/api/admin/statistics')->assertOk()->json('data');
    expect($analytics['totals'])->toMatchArray(['customers' => 1, 'courtesy' => 1, 'connections' => 1])
        ->and($analytics['channels'][0]['count'])->toBe(1)
        ->and($analytics['statuses'][0]['count'])->toBe(1);

    $revenue = $this->getJson('/api/admin/statistics/revenue')->assertOk()->json('data');
    expect($revenue['totals']['all_time'])->toBe(9900)
        ->and($revenue['by_plan'][0]['total'])->toBe(9900)
        ->and($revenue['by_method'][0]['total'])->toBe(9900);

    $volume = $this->getJson('/api/admin/conversations-overview')->assertOk()->json('data');
    expect($volume['totals']['messages'])->toBe(1)
        ->and($volume['totals']['pending'])->toBe(1)
        ->and($volume['by_tenant'])->toHaveCount(1);

    // Asked about by name, it still answers.
    $this->getJson("/api/admin/conversations-overview?tenant_id={$courtesy->id}")->assertJsonPath('data.totals.messages', 1);

    $this->getJson('/api/admin/customers/summary')
        ->assertJsonPath('data.total', 1)->assertJsonPath('data.courtesy', 1)->assertJsonPath('data.new_7d', 1);
});

it('keeps courtesy customers in the list, labelled and filterable', function () {
    $normal = categoryTenant();
    $courtesy = categoryTenant(CustomerCategory::Courtesy);
    $this->actingAs(categoryAdmin(['bo.customers.view']), 'sanctum');

    $this->getJson('/api/admin/customers')->assertJsonPath('meta.total', 2);
    $this->getJson('/api/admin/customers?category=courtesy')
        ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $courtesy->id)->assertJsonPath('data.0.category', 'courtesy');
    $this->getJson('/api/admin/customers?category=normal')->assertJsonPath('data.0.id', $normal->id);
});

it('changes the category of several customers at once, and only for who may edit', function () {
    [$a, $b] = [categoryTenant(), categoryTenant()];

    $this->actingAs(categoryAdmin(['bo.customers.view']), 'sanctum');
    $this->putJson('/api/admin/customers/category', ['category' => 'courtesy', 'tenant_ids' => [$a->id]])->assertForbidden();

    $this->actingAs(categoryAdmin(['bo.customers.update']), 'sanctum');
    $this->putJson('/api/admin/customers/category', ['category' => 'courtesy', 'tenant_ids' => [$a->id, $b->id]])
        ->assertOk()->assertJsonPath('data.changed', 2);
    expect($a->fresh()->category)->toBe(CustomerCategory::Courtesy)
        ->and(AuditLog::where('action', 'customers.category')->count())->toBe(1);

    $this->putJson('/api/admin/customers/category', ['category' => 'normal', 'tenant_ids' => [$a->id]])->assertOk();
    expect($a->fresh()->category)->toBe(CustomerCategory::Normal);
    $this->putJson('/api/admin/customers/category', ['category' => 'vip', 'tenant_ids' => [$a->id]])->assertUnprocessable();
});

it('marks a customer as courtesy while granting a plan by hand, only when asked', function () {
    [$a, $b] = [categoryTenant(), categoryTenant()];
    $this->actingAs(categoryAdmin(['bo.subscriptions.manage']), 'sanctum');

    $this->postJson("/api/admin/customers/{$a->id}/subscription", ['courtesy' => true])->assertCreated();
    $this->postJson("/api/admin/customers/{$b->id}/subscription", [])->assertCreated();

    expect($a->fresh()->category)->toBe(CustomerCategory::Courtesy)
        ->and($a->fresh()->currentSubscription->status)->toBe(SubscriptionStatus::Manual)
        ->and($b->fresh()->category)->toBe(CustomerCategory::Normal);
});

it('turns the workspaces on a hand-granted plan today into courtesy ones', function () {
    [$manual, $paying] = [categoryTenant(), categoryTenant()];
    foreach ([[$manual, 'manual'], [$paying, 'active']] as [$tenant, $status]) {
        $subscription = $tenant->subscriptions()->first();
        $subscription->update(['status' => $status]);
        DB::table('tenants')->where('id', $tenant->id)->update(['current_subscription_id' => $subscription->id]);
    }

    $migration = require database_path('migrations/2026_12_15_000100_add_category_to_tenants_table.php');
    $migration->down();
    expect(Schema::hasColumn('tenants', 'category'))->toBeFalse();
    $migration->up();

    expect($manual->fresh()->category)->toBe(CustomerCategory::Courtesy)
        ->and($paying->fresh()->category)->toBe(CustomerCategory::Normal);
});
