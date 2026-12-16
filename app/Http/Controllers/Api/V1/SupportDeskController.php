<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ApiKey;
use App\Services\SupportDesk\SupportDeskReader;
use App\Services\SupportDesk\SupportDeskWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * GET /api/v1/support-desk/conversations[/{id}] — the workspace's support queue,
 * read by its own back office to notice customers left without an answer.
 * POST /api/v1/support-desk/conversations/{id}/messages — a member of the team
 * answering one of them from there.
 * GET /api/v1/support-desk/groups/{jid}/messages — what people wrote in the
 * team's own WhatsApp group, where those notices land. Only the groups named in
 * services.support_desk.groups.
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
        private SupportDeskWriter $writer,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId($request);

        $data = $request->validate([
            'connections' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'hours' => ['sometimes', 'integer', 'min:1', 'max:168'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:300'],
            'ids' => ['sometimes', 'nullable', 'string', 'max:2000', 'regex:/^\d+(,\d+)*$/'],
        ]);

        $connections = array_values(array_filter(array_map('trim', explode(',', (string) ($data['connections'] ?? '')))));

        return response()->json(['data' => $this->reader->queue(
            $tenantId,
            $connections,
            (int) ($data['hours'] ?? 48),
            (int) ($data['limit'] ?? 200),
            array_map('intval', array_filter(explode(',', (string) ($data['ids'] ?? '')))),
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

    public function reply(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->tenantId($request);

        $data = $request->validate([
            'user_id' => ['required', 'integer', 'min:1'],
            'text' => ['required', 'string', 'max:4096'],
        ]);

        // Required for the same reason as in ConversationMessageController: a
        // retry after a timeout must not become a second message to a customer.
        $idempotencyKey = trim((string) $request->header('Idempotency-Key'));

        if ($idempotencyKey === '' || mb_strlen($idempotencyKey) > 180) {
            throw ValidationException::withMessages([
                'Idempotency-Key' => 'Envie um cabeçalho Idempotency-Key (até 180 caracteres) e repita-o em cada retentativa.',
            ]);
        }

        if (trim($data['text']) === '') {
            throw ValidationException::withMessages(['text' => 'O texto da mensagem não pode ser vazio.']);
        }

        $result = $this->writer->reply(
            $tenantId,
            $request->attributes->get('api_key'),
            'support-desk:'.$idempotencyKey,
            $id,
            (int) $data['user_id'],
            trim($data['text']),
        );

        return response()->json(['data' => $result['body']], $result['status']);
    }

    public function groupMessages(Request $request, string $jid): JsonResponse
    {
        $tenantId = $this->tenantId($request);

        abort_unless(in_array($jid, config('services.support_desk.groups', []), true), 404);

        $data = $request->validate([
            'after' => ['sometimes', 'integer', 'min:0'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json($this->reader->groupMessages(
            $tenantId,
            $jid,
            isset($data['after']) ? (int) $data['after'] : null,
            (int) ($data['limit'] ?? 50),
        ));
    }

    private function tenantId(Request $request): int
    {
        /** @var ApiKey $key */
        $key = $request->attributes->get('api_key');

        abort_unless(in_array((int) $key->tenant_id, config('services.support_desk.tenants', []), true), 404);

        return (int) $key->tenant_id;
    }
}
