<?php

namespace App\Services\Flow;

use App\Models\Flow;
use Generator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The shape of many flows — what each one's thumbnail is drawn from.
 *
 * Read as plain rows, a batch of flows at a time, and handed over one flow at
 * a time. The list used to load every node and edge as a model first: one
 * workspace with 1,565 flows (57 thousand nodes, 88 thousand edges) needed
 * 319 MB for that, over PHP's 256 MB, so its Flows page answered 500.
 */
final class FlowPreviews
{
    /** Nodes read together. A flow bigger than this is read on its own. */
    public const NODES_PER_BATCH = 2000;

    /**
     * Each flow with its preview, in the order given. Consume it as it comes:
     * collecting the previews first brings back the problem it solves.
     *
     * @param  Collection<int, Flow>  $flows  With `nodes_count` loaded.
     * @return Generator<int, array{0: Flow, 1: array{nodes: list<array{id: int, type: string, x: float, y: float}>, edges: list<array{source: int, target: int}>}}>
     */
    public static function each(Collection $flows): Generator
    {
        $batch = [];
        $nodes = 0;

        foreach ($flows as $flow) {
            if ($batch !== [] && $nodes + $flow->nodes_count > self::NODES_PER_BATCH) {
                yield from self::read($batch);

                $batch = [];
                $nodes = 0;
            }

            $batch[] = $flow;
            $nodes += $flow->nodes_count;
        }

        if ($batch !== []) {
            yield from self::read($batch);
        }
    }

    /** @param  non-empty-list<Flow>  $flows */
    private static function read(array $flows): Generator
    {
        $ids = array_map(fn (Flow $flow) => $flow->id, $flows);
        $nodes = [];
        $edges = [];

        // Never `data`: message bodies, AI prompts and HTTP headers.
        $nodeRows = DB::table('flow_nodes')
            ->whereIn('flow_id', $ids)
            ->orderBy('id')
            ->get(['id', 'flow_id', 'type', 'position_x', 'position_y']);

        foreach ($nodeRows as $row) {
            $nodes[$row->flow_id][] = [
                'id' => (int) $row->id,
                'type' => $row->type,
                'x' => (float) $row->position_x,
                'y' => (float) $row->position_y,
            ];
        }

        // An edge belongs to the flow of the node it leaves, as in Flow::edges().
        $edgeRows = DB::table('flow_edges')
            ->join('flow_nodes', 'flow_nodes.id', '=', 'flow_edges.source_node_id')
            ->whereIn('flow_nodes.flow_id', $ids)
            ->orderBy('flow_edges.id')
            ->get(['flow_nodes.flow_id', 'flow_edges.source_node_id', 'flow_edges.target_node_id']);

        foreach ($edgeRows as $row) {
            $edges[$row->flow_id][] = [
                'source' => (int) $row->source_node_id,
                'target' => (int) $row->target_node_id,
            ];
        }

        foreach ($flows as $flow) {
            yield [$flow, [
                'nodes' => $nodes[$flow->id] ?? [],
                'edges' => $edges[$flow->id] ?? [],
            ]];
        }
    }
}
