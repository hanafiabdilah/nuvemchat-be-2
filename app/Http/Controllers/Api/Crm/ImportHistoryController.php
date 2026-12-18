<?php

namespace App\Http\Controllers\Api\Crm;

use App\Http\Controllers\Controller;
use App\Models\CrmImportBatch;
use App\Services\Crm\ImportUndo;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The spreadsheets brought into the CRM, and taking one back.
 *
 * Gated on `crm-data.import` (the route) — the people who bring files in are
 * the ones who notice a wrong one — plus the delete permission of what the
 * import made, because undoing it is deleting those records.
 */
class ImportHistoryController extends Controller
{
    public function __construct(private readonly ImportUndo $undo) {}

    public function index(Request $request)
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in([CrmImportBatch::KIND_CUSTOMERS, CrmImportBatch::KIND_LEADS])],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $batches = CrmImportBatch::query()
            ->where('tenant_id', $request->user()->tenant_id)
            ->where('kind', $data['kind'])
            ->with(['user:id,name', 'undoneBy:id,name'])
            ->withCount($data['kind'] === CrmImportBatch::KIND_LEADS ? 'leads as remaining' : 'customers as remaining')
            ->latest('id')
            ->paginate(20);

        return response()->json([
            'data' => $batches->getCollection()->map(fn (CrmImportBatch $batch) => $this->present($batch))->values(),
            'meta' => [
                'current_page' => $batches->currentPage(),
                'last_page' => $batches->lastPage(),
                'total' => $batches->total(),
            ],
        ]);
    }

    /** What undoing would delete and what it would leave, before anything is deleted. */
    public function preview(Request $request, int $id)
    {
        $batch = $this->batch($request, $id);

        return response()->json($this->undo->preview($batch));
    }

    public function undo(Request $request, int $id)
    {
        $batch = $this->batch($request, $id);

        if ($batch->undone_at !== null) {
            return response()->json(['message' => __('crm.import.undo.already'), 'code' => 'import_already_undone'], 409);
        }

        $result = $this->undo->undo($batch, $request->user());

        return response()->json([
            'result' => $result,
            'data' => $this->present($batch->fresh(['user:id,name', 'undoneBy:id,name'])->loadCount(
                $batch->kind === CrmImportBatch::KIND_LEADS ? 'leads as remaining' : 'customers as remaining'
            )),
        ]);
    }

    private function batch(Request $request, int $id): CrmImportBatch
    {
        $batch = CrmImportBatch::query()
            ->where('tenant_id', $request->user()->tenant_id)
            ->findOrFail($id);

        $permission = $batch->kind === CrmImportBatch::KIND_LEADS ? 'leads.delete' : 'customers.delete';

        if (! $request->user()->can($permission)) {
            throw new HttpException(403, __('crm.bulk.forbidden'));
        }

        return $batch;
    }

    /** @return array<string, mixed> */
    private function present(CrmImportBatch $batch): array
    {
        return [
            'id' => $batch->id,
            'kind' => $batch->kind,
            'file_name' => $batch->file_name,
            'user' => $batch->user ? ['id' => $batch->user->id, 'name' => $batch->user->name] : null,
            'created_count' => $batch->created_count,
            'updated_count' => $batch->updated_count,
            'skipped_count' => $batch->skipped_count,
            // What this import created that is still here.
            'remaining' => (int) ($batch->remaining ?? 0),
            'reconstructed' => $batch->reconstructed,
            'undone_at' => $batch->undone_at?->toIso8601String(),
            'undone_by' => $batch->undoneBy ? ['id' => $batch->undoneBy->id, 'name' => $batch->undoneBy->name] : null,
            'undo_result' => $batch->undo_result,
            'created_at' => $batch->created_at?->toIso8601String(),
        ];
    }
}
