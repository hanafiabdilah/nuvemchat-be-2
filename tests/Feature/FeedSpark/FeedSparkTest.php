<?php

use App\Enums\FeedSpark\FeedSparkTransferStatus;
use App\Models\Admin;
use App\Models\CreditTransaction;
use App\Models\CreditWallet;
use App\Models\FeedSparkTransfer;
use App\Models\Setting;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Credits\CreditService;
use App\Services\FeedSpark\FeedSparkConfig;
use App\Services\FeedSpark\FeedSparkService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * Pingly as a Feed Spark partner: open Feed Spark as yourself, and carry credit
 * there from the workspace balance — debited here, delivered by a job, given
 * back only when Feed Spark refuses.
 */
uses(RefreshDatabase::class);

const FS_BASE = 'https://creator.awenhub.com.br/api/partner/v1';

beforeEach(function () {
    Http::preventStrayRequests();
    Setting::set(FeedSparkConfig::KEY_API_KEY, 'fsp_test_key');
});

function feedSparkUser(int $balanceCents = 0, string $currency = 'BRL', array $permissions = ['billing.view', 'billing.manage']): User
{
    foreach (['billing.view', 'billing.manage'] as $permission) {
        Permission::findOrCreate($permission, 'web');
    }

    $user = User::factory()->create(['whatsapp_verified_at' => now()]);
    $tenant = Tenant::create(['user_id' => $user->id]);
    $user->forceFill(['tenant_id' => $tenant->id])->save();

    if ($permissions !== []) {
        $user->givePermissionTo($permissions);
    }

    CreditWallet::create(['tenant_id' => $tenant->id, 'balance_cents' => $balanceCents, 'currency' => $currency]);

    return $user->fresh();
}

function feedSparkLinked(string $status = 'active'): array
{
    return ['linked' => true, 'status' => $status, 'billing' => 'credits', 'balanceBrl' => 12.5];
}

function feedSparkBalance(User $user): int
{
    return app(CreditService::class)->balanceCents($user->tenant);
}

test('opening Feed Spark asks for a link as this person, with a bearer key', function () {
    $user = feedSparkUser();
    Sanctum::actingAs($user);

    Http::fake([FS_BASE.'/links' => Http::response([
        'url' => 'https://creator.awenhub.com.br/partner/login?t=abc',
        'expiresAt' => '2026-12-10T12:02:00Z',
        'linked' => false,
    ], 201)]);

    $this->postJson('/api/feed-spark/link')
        ->assertCreated()
        ->assertJsonPath('data.url', 'https://creator.awenhub.com.br/partner/login?t=abc')
        ->assertJsonPath('data.linked', false);

    Http::assertSent(function (HttpRequest $request) use ($user) {
        return $request->url() === FS_BASE.'/links'
            && $request->hasHeader('Authorization', 'Bearer fsp_test_key')
            && $request['externalId'] === (string) $user->id
            && $request['tenantId'] === (string) $user->tenant_id
            && $request['email'] === $user->email
            && in_array($request['locale'], ['pt-BR', 'en'], true);
    });
});

test('Feed Spark\'s own error sentence never reaches the customer', function () {
    Sanctum::actingAs(feedSparkUser());

    Http::fake([FS_BASE.'/links' => Http::response([
        'code' => 'invalid_request',
        'error' => 'email: Invalid email address (zod issue #42)',
    ], 400)]);

    $this->postJson('/api/feed-spark/link')
        ->assertStatus(502)
        ->assertJsonPath('code', 'feed_spark_unavailable')
        ->assertDontSee('zod issue');
});

test('a transfer debits the balance and the job delivers it with a stable reference', function () {
    $user = feedSparkUser(10_000);
    Sanctum::actingAs($user);

    Http::fake([
        FS_BASE.'/accounts/*' => Http::response(feedSparkLinked()),
        FS_BASE.'/transfers' => Http::response([
            'transfer' => ['id' => 'tr_1', 'externalId' => (string) $user->id, 'amountBrl' => 25.5, 'reference' => 'x', 'createdAt' => '2026-12-10T12:00:00Z'],
            'balanceBrl' => 38,
        ], 201),
    ]);

    $this->postJson('/api/feed-spark/transfers', ['amount_cents' => 2550])
        ->assertCreated()
        ->assertJsonPath('data.amount_cents', 2550)
        ->assertJsonPath('data.status', 'completed');

    $transfer = FeedSparkTransfer::sole();

    expect($transfer->status)->toBe(FeedSparkTransferStatus::Completed)
        ->and($transfer->feed_spark_transfer_id)->toBe('tr_1')
        ->and(feedSparkBalance($user))->toBe(10_000 - 2550)
        ->and(CreditTransaction::where('reference', $transfer->ledgerReference())->exists())->toBeTrue();

    Http::assertSent(fn (HttpRequest $request) => $request->url() === FS_BASE.'/transfers'
        && $request['amountBrl'] == 25.5
        && $request['reference'] === $transfer->reference
        && preg_match('/^[A-Za-z0-9._:-]{1,100}$/', $request['reference']) === 1);
});

test('no account yet: nothing is debited and the person is told to open Feed Spark first', function () {
    $user = feedSparkUser(10_000);
    Sanctum::actingAs($user);

    Http::fake([FS_BASE.'/accounts/*' => Http::response(['linked' => false])]);

    $this->postJson('/api/feed-spark/transfers', ['amount_cents' => 1000])
        ->assertStatus(422)
        ->assertJsonPath('code', 'feed_spark_not_linked');

    expect(FeedSparkTransfer::count())->toBe(0)
        ->and(feedSparkBalance($user))->toBe(10_000);
    Http::assertNotSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/transfers'));
});

test('a disabled account is refused before any debit', function () {
    $user = feedSparkUser(10_000);
    Sanctum::actingAs($user);

    Http::fake([FS_BASE.'/accounts/*' => Http::response(feedSparkLinked('disabled'))]);

    $this->postJson('/api/feed-spark/transfers', ['amount_cents' => 1000])
        ->assertStatus(409)
        ->assertJsonPath('code', 'feed_spark_account_disabled');

    expect(feedSparkBalance($user))->toBe(10_000);
});

test('a refusal from Feed Spark gives the debit back', function () {
    $user = feedSparkUser(10_000);
    Sanctum::actingAs($user);

    Http::fake([
        FS_BASE.'/accounts/*' => Http::response(feedSparkLinked()),
        FS_BASE.'/transfers' => Http::response(['code' => 'account_disabled', 'error' => 'disabled'], 409),
    ]);

    $this->postJson('/api/feed-spark/transfers', ['amount_cents' => 3000])->assertCreated();

    $transfer = FeedSparkTransfer::sole();

    expect($transfer->status)->toBe(FeedSparkTransferStatus::Reversed)
        ->and($transfer->error_code)->toBe('account_disabled')
        ->and(feedSparkBalance($user))->toBe(10_000)
        ->and(CreditTransaction::where('reference', 'reversal:'.$transfer->ledgerReference())->exists())->toBeTrue();
});

test('a 5xx or timeout keeps the money out and retries with the same reference', function () {
    $user = feedSparkUser(10_000);

    Http::fakeSequence(FS_BASE.'/transfers')
        ->push(['code' => 'server_error', 'error' => 'boom'], 503)
        ->push(['transfer' => ['id' => 'tr_9'], 'balanceBrl' => 50], 200);
    Http::fake([FS_BASE.'/accounts/*' => Http::response(feedSparkLinked())]);

    $service = app(FeedSparkService::class);

    // The job itself is not run here: deliver() is what the job and the sweep call.
    \Illuminate\Support\Facades\Queue::fake();
    $transfer = $service->transfer($user, 4000);

    expect($service->deliver($transfer->fresh()))->toBeFalse();

    $transfer->refresh();
    expect($transfer->status)->toBe(FeedSparkTransferStatus::Pending)
        ->and($transfer->error_code)->toBe('server_error')
        ->and(feedSparkBalance($user))->toBe(6_000);

    expect($service->deliver($transfer))->toBeTrue();

    $transfer->refresh();
    expect($transfer->status)->toBe(FeedSparkTransferStatus::Completed)
        ->and(feedSparkBalance($user))->toBe(6_000);

    $references = collect(Http::recorded())
        ->map(fn ($pair) => $pair[0])
        ->filter(fn (HttpRequest $request) => str_ends_with($request->url(), '/transfers'))
        ->map(fn (HttpRequest $request) => $request['reference'])
        ->unique();

    expect($references)->toHaveCount(1);
});

test('the sweep re-sends pending transfers that went quiet', function () {
    $user = feedSparkUser(10_000);
    \Illuminate\Support\Facades\Queue::fake();

    Http::fake([FS_BASE.'/accounts/*' => Http::response(feedSparkLinked())]);
    $transfer = app(FeedSparkService::class)->transfer($user, 1000);
    $transfer->forceFill(['created_at' => now()->subHour(), 'last_attempt_at' => now()->subHour()])->save();

    $this->artisan('feed-spark:retry-transfers')->assertSuccessful();

    \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\SendFeedSparkTransfer::class, 2);
});

test('insufficient balance is refused with the shortfall', function () {
    $user = feedSparkUser(500);
    Sanctum::actingAs($user);

    Http::fake([FS_BASE.'/accounts/*' => Http::response(feedSparkLinked())]);

    $this->postJson('/api/feed-spark/transfers', ['amount_cents' => 2000])
        ->assertStatus(422)
        ->assertJsonPath('code', 'insufficient_credit')
        ->assertJsonPath('shortfall_cents', 1500);

    expect(FeedSparkTransfer::count())->toBe(0);
});

test('a wallet in another currency cannot pay Feed Spark', function () {
    Sanctum::actingAs(feedSparkUser(10_000, 'IDR'));
    Http::fake();

    $this->postJson('/api/feed-spark/transfers', ['amount_cents' => 1000])
        ->assertStatus(422)
        ->assertJsonPath('code', 'feed_spark_currency_unsupported');

    Http::assertNothingSent();
});

test('only people who manage billing can move money', function () {
    Sanctum::actingAs(feedSparkUser(10_000, 'BRL', ['billing.view']));
    Http::fake();

    $this->postJson('/api/feed-spark/transfers', ['amount_cents' => 1000])->assertForbidden();
});

test('amounts outside Feed Spark\'s limits are refused', function () {
    Sanctum::actingAs(feedSparkUser(10_000_000));
    Http::fake();

    $this->postJson('/api/feed-spark/transfers', ['amount_cents' => 1_000_001])->assertUnprocessable();
    $this->postJson('/api/feed-spark/transfers', ['amount_cents' => 50])->assertUnprocessable();
});

test('the page reads the account and the workspace balance in one call', function () {
    $user = feedSparkUser(7_000);
    Sanctum::actingAs($user);

    Http::fake([FS_BASE.'/accounts/*' => Http::response(feedSparkLinked())]);

    $this->getJson('/api/feed-spark')
        ->assertOk()
        ->assertJsonPath('data.configured', true)
        ->assertJsonPath('data.account.linked', true)
        ->assertJsonPath('data.account.balance_cents', 1250)
        ->assertJsonPath('data.wallet.balance_cents', 7_000)
        ->assertJsonPath('data.can_transfer', true);
});

test('without a key the page says so and Feed Spark is never called', function () {
    Setting::set(FeedSparkConfig::KEY_API_KEY, '');
    Sanctum::actingAs(feedSparkUser());
    Http::fake();

    $this->getJson('/api/feed-spark')->assertOk()->assertJsonPath('data.configured', false);
    $this->getJson('/api/user')->assertOk()->assertJsonPath('data.platform.feed_spark', false);

    Http::assertNothingSent();
});

function feedSparkAdmin(): Admin
{
    $role = Role::findOrCreate('super-admin', 'web');
    $role->forceFill(['is_platform' => true])->save();
    $role->givePermissionTo(Permission::findOrCreate('bo.settings.manage', 'web'));

    $admin = Admin::factory()->create();
    $admin->assignRole($role);

    return $admin;
}

test('the Back Office saves the key, masks it, and keeps it on a blank save', function () {
    Setting::set(FeedSparkConfig::KEY_API_KEY, '');
    $admin = feedSparkAdmin();

    $this->actingAs($admin, 'sanctum')
        ->putJson('/api/admin/settings', ['feed_spark' => ['api_key' => 'fsp_live_secret_9876']])
        ->assertOk();

    expect(FeedSparkConfig::apiKey())->toBe('fsp_live_secret_9876');

    $this->actingAs($admin, 'sanctum')
        ->putJson('/api/admin/settings', ['feed_spark' => ['api_key' => '', 'base_url' => 'https://staging.example.com/api/partner/v1/']])
        ->assertOk();

    expect(FeedSparkConfig::apiKey())->toBe('fsp_live_secret_9876')
        ->and(FeedSparkConfig::baseUrl())->toBe('https://staging.example.com/api/partner/v1');

    $this->actingAs($admin, 'sanctum')
        ->getJson('/api/admin/settings')
        ->assertOk()
        ->assertJsonPath('data.feed_spark.api_key_set', true)
        ->assertJsonPath('data.feed_spark.recharge_url', FeedSparkConfig::rechargeUrl())
        ->assertDontSee('fsp_live_secret_9876');
});

test('the Back Office connection test reads an account nobody has', function () {
    Http::fake([FS_BASE.'/accounts/pingly-connection-test' => Http::response(['linked' => false])]);

    $this->actingAs(feedSparkAdmin(), 'sanctum')
        ->getJson('/api/admin/feed-spark/test')
        ->assertOk()
        ->assertJsonPath('ok', true);
});

test('a rejected key shows the operator Feed Spark\'s words', function () {
    Http::fake([FS_BASE.'/accounts/*' => Http::response(['code' => 'unauthorized', 'error' => 'Invalid partner key'], 401)]);

    $this->actingAs(feedSparkAdmin(), 'sanctum')
        ->getJson('/api/admin/feed-spark/test')
        ->assertStatus(502)
        ->assertJsonPath('ok', false)
        ->assertJsonPath('status', 401)
        ->assertJsonPath('code', 'unauthorized');
});
