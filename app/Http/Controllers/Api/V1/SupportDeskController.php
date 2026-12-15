<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ApiKey;
use App\Services\SupportDesk\SupportDeskReader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/v1/support-desk/conversations[/{id}] — the workspace's support queue,
 * read by its own back office to notice customers left without an answer.
 *
 * Only for the workspaces named in services.support_desk.tenants. Until this
 * existed an API key could send but never read, and the keys already handed to
 * integrators were issued under that understanding; for everybody else the
 * route does not exist.
 */
class SupportDeskController extends Controller
{
    public function __construct(
        private SupportDeskReader $reader,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId($request);

        $data = $request->validate([
            'connections' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'hours' => ['sometimes', 'integer', 'min:1', 'max:168'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:300'],
        ]);

        $connections = array_values(array_filter(array_map('trim', explode(',', (string) ($data['connections'] ?? '')))));

        return response()->json(['data' => $this->reader->queue(
            $tenantId,
            $connections,
            (int) ($data['hours'] ?? 48),
            (int) ($data['limit'] ?? 200),
        )]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->tenantId($request);

        $data = $request->validate(['messages' => ['sometimes', 'integer', 'min:1', 'max:80']]);

        $conversation = $this->reader->conversation($tenantId, $id, (int) ($data['messages'] ?? 40));

        abort_if($conversation === null, 404);

        return response()->json(['data' => $conversation]);
    }

    private function tenantId(Request $request): int
    {
        /** @var ApiKey $key */
        $key = $request->attributes->get('api_key');

        abort_unless(in_array((int) $key->tenant_id, config('services.support_desk.tenants', []), true), 404);

        return (int) $key->tenant_id;
    }
}
