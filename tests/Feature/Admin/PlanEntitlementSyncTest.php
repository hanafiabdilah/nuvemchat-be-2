<?php

use App\Events\SubscriptionUpdated;
use App\Models\Admin;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Billing\SubscriptionGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function syncPlanAdmin(): Admin
{
    $role = Role::findOrCreate('super-admin', 'web');
    $role->forceFill(['is_platform' => true])->save();
    $role->givePermissionTo(Permission::findOrCreate('bo.plans.manage', 'web'));

    $admin = Admin::factory()->create();
    $admin->assignRole($role);

    return $admin;
}

function syncPlan(): Plan
{
    return Plan::create([
        'name' => 'Starter',
        'slug' => 'starter-'.uniqid(),
        'price_cents' => 4900,
        'billing_cycle' => 'monthly',
        'features' => ['chat' => true, 'crm' => false],
        'quotas' => ['max_whatsapp_connections' => 1, 'max_other_connections' => 1, 'max_agents' => 2],
    ]);
}

function syncTenantOn(Plan $plan, string $status = 'active', bool $current = true): array
{
    $owner = User::factory()->create();
    $tenant = Tenant::create(['user_id' => $owner->id]);
    $owner->update(['tenant_id' => $tenant->id]);

    $subscription = Subscription::create([
        'tenant_id' => $tenant->id,
        'plan_id' => $plan->id,
        'status' => $status,
        'price_cents' => 4900,
        'features_snapshot' => $plan->features,
        'quotas_snapshot' => $plan->quotas,
        'current_period_start' => now()->subDays(3),
        'current_period_end' => now()->addDays(27),
    ]);

    if ($current) {
        $tenant->update(['current_subscription_id' => $subscription->id]);
    }

    return [$tenant->fresh(), $subscription];
}

function syncPayload(Plan $plan, array $overrides = []): array
{
    return array_merge([
        'name' => $plan->name,
        'price_cents' => $plan->price_cents,
        'billing_cycle' => 'monthly',
        'features' => $plan->features,
        'quotas' => $plan->quotas,
    ], $overrides);
}

test('editing a plan carries its features and quotas onto active subscriptions', function () {
    $plan = syncPlan();
    [$tenant] = syncTenantOn($plan);
    $gate = app(SubscriptionGate::class);

    // Warm the cache the enforcement path reads.
    expect($gate->feature($tenant, 'crm'))->toBeFalse();
    expect($gate->quota($tenant, 'max_agents'))->toBe(2);

    $this->actingAs(syncPlanAdmin(), 'sanctum')
        ->putJson("/api/admin/plans/{$plan->id}", syncPayload($plan, [
            'features' => ['chat' => true, 'crm' => true],
            'quotas' => ['max_whatsapp_connections' => 1, 'max_other_connections' => 1, 'max_agents' => 5],
        ]))
        ->assertOk()
        ->assertJsonPath('meta.subscriptions_updated', 1);

    $tenant = $tenant->fresh();
    expect($gate->feature($tenant, 'crm'))->toBeTrue();
    expect($gate->quota($tenant, 'max_agents'))->toBe(5);
});

test('the price an existing subscription was sold at does not move', function () {
    $plan = syncPlan();
    [, $subscription] = syncTenantOn($plan);

    $this->actingAs(syncPlanAdmin(), 'sanctum')
        ->putJson("/api/admin/plans/{$plan->id}", syncPayload($plan, [
            'price_cents' => 9900,
            'features' => ['chat' => true, 'crm' => true],
        ]))
        ->assertOk();

    $subscription->refresh();
    expect($subscription->price_cents)->toBe(4900);
    expect($subscription->features_snapshot['crm'])->toBeTrue();
});

test('cancelled subscriptions keep what they were sold', function () {
    $plan = syncPlan();
    [, $cancelled] = syncTenantOn($plan, 'cancelled');
    [, $suspended] = syncTenantOn($plan, 'suspended');

    $this->actingAs(syncPlanAdmin(), 'sanctum')
        ->putJson("/api/admin/plans/{$plan->id}", syncPayload($plan, [
            'features' => ['chat' => true, 'crm' => true],
        ]))
        ->assertOk()
        ->assertJsonPath('meta.subscriptions_updated', 1);

    expect($cancelled->fresh()->features_snapshot['crm'])->toBeFalse();
    expect($suspended->fresh()->features_snapshot['crm'])->toBeTrue();
});

test('only the workspace current subscription tells the dashboard to reload', function () {
    Event::fake([SubscriptionUpdated::class]);

    $plan = syncPlan();
    syncTenantOn($plan);
    syncTenantOn($plan, 'past_due', current: false);

    $this->actingAs(syncPlanAdmin(), 'sanctum')
        ->putJson("/api/admin/plans/{$plan->id}", syncPayload($plan, [
            'features' => ['chat' => true, 'crm' => true],
        ]))
        ->assertOk()
        ->assertJsonPath('meta.subscriptions_updated', 2);

    Event::assertDispatchedTimes(SubscriptionUpdated::class, 1);
});

test('saving a plan without touching features or quotas updates no subscription', function () {
    Event::fake([SubscriptionUpdated::class]);

    $plan = syncPlan();
    syncTenantOn($plan);

    $this->actingAs(syncPlanAdmin(), 'sanctum')
        ->putJson("/api/admin/plans/{$plan->id}", syncPayload($plan, ['name' => 'Starter renamed']))
        ->assertOk()
        ->assertJsonPath('meta.subscriptions_updated', 0);

    Event::assertNotDispatched(SubscriptionUpdated::class);
});

test('add-ons bought on top still raise the new included limit', function () {
    $plan = syncPlan();
    [$tenant, $subscription] = syncTenantOn($plan);
    $subscription->update(['addons' => ['agents' => 3]]);

    $this->actingAs(syncPlanAdmin(), 'sanctum')
        ->putJson("/api/admin/plans/{$plan->id}", syncPayload($plan, [
            'quotas' => ['max_whatsapp_connections' => 1, 'max_other_connections' => 1, 'max_agents' => 5],
        ]))
        ->assertOk();

    expect(app(SubscriptionGate::class)->quota($tenant->fresh(), 'max_agents'))->toBe(8);
});
