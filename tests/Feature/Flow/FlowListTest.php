<?php

use App\Models\Flow;
use App\Models\FlowEdge;
use App\Models\FlowNode;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Flow\FlowPreviews;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Spatie\Permission\Models\Permission;

uses(RefreshDatabase::class);

/**
 * GET /api/flows: every flow with the shape its thumbnail is drawn from.
 *
 * On 30 Nov 2026 it ran out of memory for a workspace with 1,565 flows: the
 * nodes and edges of all of them were loaded as models before the first one
 * was written out.
 */
function flowListUser(): User
{
    config(['services.billing.enforce' => false]);

    $user = User::factory()->create();
    $user->forceFill(['tenant_id' => Tenant::create(['user_id' => $user->id])->id])->save();
    Permission::findOrCreate('flows.view', 'web');
    $user->givePermissionTo('flows.view');

    return $user->fresh();
}

/** A flow of $nodes nodes in a line, joined one to the next. */
function flowListFlow(int $tenantId, string $name, int $nodes): Flow
{
    $flow = Flow::create(['tenant_id' => $tenantId, 'name' => $name]);

    foreach (array_chunk(range(0, max(0, $nodes - 1)), 500) as $chunk) {
        DB::table('flow_nodes')->insert(array_map(fn (int $i) => [
            'flow_id' => $flow->id,
            'type' => $i === 0 ? 'start' : 'message',
            'data' => json_encode(['messages' => [['body' => 'secret copy']]]),
            'position_x' => $i * 10,
            'position_y' => -$i,
        ], $nodes === 0 ? [] : $chunk));
    }

    $ids = DB::table('flow_nodes')->where('flow_id', $flow->id)->orderBy('id')->pluck('id')->all();

    foreach (array_chunk(array_slice($ids, 1), 500, true) as $chunk) {
        DB::table('flow_edges')->insert(array_map(
            fn (int $key) => ['source_node_id' => $ids[$key], 'target_node_id' => $ids[$key + 1]],
            array_keys($chunk),
        ));
    }

    return $flow;
}

test('each flow comes with its own shape, by name, and never with its content', function () {
    $user = flowListUser();
    $sales = flowListFlow($user->tenant_id, 'Vendas "açaí" / 2026', 3);
    $empty = flowListFlow($user->tenant_id, 'Boas-vindas', 0);
    flowListFlow(flowListUser()->tenant_id, 'De outra empresa', 2);

    $response = $this->actingAs($user)->getJson('/api/flows')->assertOk();
    $nodes = FlowNode::where('flow_id', $sales->id)->orderBy('id')->pluck('id')->all();

    expect($response->headers->get('Content-Type'))->toContain('application/json')
        ->and($response->json('data.*.name'))->toBe(['Boas-vindas', 'Vendas "açaí" / 2026'])
        ->and($response->json('data.0'))->toMatchArray([
            'id' => $empty->id,
            'nodes_count' => 0,
            'preview' => ['nodes' => [], 'edges' => []],
        ])
        ->and($response->json('data.1.nodes_count'))->toBe(3)
        ->and($response->json('data.1.translation'))->toMatchArray(['enabled' => false])
        ->and($response->json('data.1.preview'))->toEqual([
            'nodes' => [
                ['id' => $nodes[0], 'type' => 'start', 'x' => 0.0, 'y' => 0.0],
                ['id' => $nodes[1], 'type' => 'message', 'x' => 10.0, 'y' => -1.0],
                ['id' => $nodes[2], 'type' => 'message', 'x' => 20.0, 'y' => -2.0],
            ],
            'edges' => [
                ['source' => $nodes[0], 'target' => $nodes[1]],
                ['source' => $nodes[1], 'target' => $nodes[2]],
            ],
        ])
        ->and($response->getContent())->not->toContain('secret copy');
});

test('a workspace without flows gets an empty list', function () {
    $this->actingAs(flowListUser())->getJson('/api/flows')->assertOk()->assertExactJson(['data' => []]);
});

test('the shape is never loaded as models', function () {
    $user = flowListUser();
    flowListFlow($user->tenant_id, 'Vendas', 5);

    $hydrated = 0;
    foreach ([FlowNode::class, FlowEdge::class] as $model) {
        Event::listen("eloquent.retrieved: {$model}", function () use (&$hydrated) {
            $hydrated++;
        });
    }

    $this->actingAs($user)->getJson('/api/flows')->assertOk()->assertJsonCount(5, 'data.0.preview.nodes');

    expect($hydrated)->toBe(0);
});

test('flows are read in batches by how many nodes they have, and none gets another\'s shape', function () {
    $user = flowListUser();
    $half = intdiv(FlowPreviews::NODES_PER_BATCH, 2);
    $sizes = ['a' => $half, 'b' => $half, 'c' => 1, 'd' => FlowPreviews::NODES_PER_BATCH + 1, 'e' => 0, 'f' => 2];

    foreach ($sizes as $name => $size) {
        flowListFlow($user->tenant_id, $name, $size);
    }

    $reads = [];
    DB::listen(function ($query) use (&$reads) {
        if (preg_match('/from "flow_nodes" where "flow_id" in/', $query->sql)) {
            $reads[] = count($query->bindings);
        }
    });

    $response = $this->actingAs($user)->getJson('/api/flows')->assertOk();

    // a+b fill one batch, c waits for the next, d is bigger than a batch, e+f.
    expect($reads)->toBe([2, 1, 1, 2]);

    foreach (array_values($sizes) as $i => $size) {
        expect($response->json("data.{$i}.preview.nodes"))->toHaveCount($size)
            ->and($response->json("data.{$i}.preview.edges"))->toHaveCount(max(0, $size - 1));
    }
});
