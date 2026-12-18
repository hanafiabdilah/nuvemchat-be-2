<?php

namespace App\Http\Controllers\Api\Crm;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Connection;
use App\Models\User;
use App\Services\Crm\SpreadsheetImport;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * A spreadsheet into the CRM: preview the columns, review every row, then
 * import the rows the person kept. Nothing is written before the last step.
 */
abstract class SpreadsheetImportController extends Controller
{
    abstract protected function importer(): SpreadsheetImport;

    /** What the audit log calls an import of this kind. */
    abstract protected function auditAction(): string;

    /**
     * Options only this kind of import takes, validated.
     *
     * @return array<string, mixed>
     */
    protected function extraOptions(Request $request): array
    {
        return [];
    }

    public function preview(Request $request)
    {
        $request->validate(['file' => ['required', 'file', 'max:10240']]);

        return response()->json($this->importer()->preview($request->user()->tenant_id, $request->file('file')));
    }

    public function review(Request $request)
    {
        $data = $request->validate([
            ...$this->choiceRules(),
            // Only these rows are reported back (after a correction); all are checked.
            'rows' => ['nullable', 'array', 'max:'.SpreadsheetImport::MAX_ROWS],
            'rows.*' => ['integer', 'min:0'],
        ]);

        $user = $request->user();

        return response()->json($this->importer()->review(
            $user,
            $data['token'],
            $data['mapping'],
            $data['on_match'],
            $this->options($request, $user, $data),
            isset($data['rows']) ? array_map('intval', $data['rows']) : null,
        ));
    }

    public function commit(Request $request)
    {
        $data = $request->validate([
            ...$this->choiceRules(),
            // Columns the person chose to leave out, remembered for next time.
            'ignored_columns' => ['nullable', 'array', 'max:500'],
            'ignored_columns.*' => ['integer', 'min:0'],
            // Rows the person took out on the review screen.
            'skip_rows' => ['nullable', 'array', 'max:'.SpreadsheetImport::MAX_ROWS],
            'skip_rows.*' => ['integer', 'min:0'],
        ]);

        $user = $request->user();
        $options = $this->options($request, $user, $data) + [
            'ignored_columns' => $data['ignored_columns'] ?? [],
            'skip_rows' => $data['skip_rows'] ?? [],
        ];
        $report = $this->importer()->commit($user, $data['token'], $data['mapping'], $data['on_match'], $options);

        AuditLog::record($this->auditAction(), 'Imported CRM '.$this->importer()->entity().'s', [
            'tenant_id' => $user->tenant_id,
            'created' => $report['created'],
            'updated' => $report['updated'],
            'skipped' => $report['skipped'],
            'left_out' => count($data['skip_rows'] ?? []),
            'connection_id' => $options['connection']?->id,
            'batch_id' => $report['batch_id'],
        ]);

        return response()->json($report);
    }

    /** @return array<string, mixed> */
    private function choiceRules(): array
    {
        return [
            'token' => ['required', 'string', 'max:64'],
            'mapping' => ['required', 'array'],
            'mapping.*' => ['nullable', 'integer', 'min:0'],
            'on_match' => ['required', Rule::in(SpreadsheetImport::ON_MATCH)],
            // Brazilian numbers saved without their area code (DDD) get this one.
            'area_code' => ['nullable', 'string', 'regex:/^[1-9]{2}$/'],
            // Whose attendants see the customers from the start.
            'connection_id' => ['nullable', 'integer'],
            // Cells corrected on the review screen: row index => field => value.
            'edits' => ['nullable', 'array', 'max:'.SpreadsheetImport::MAX_ROWS],
            'edits.*' => ['array', 'max:100'],
            'edits.*.*' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data  validated
     * @return array<string, mixed>
     */
    private function options(Request $request, User $user, array $data): array
    {
        $edits = [];

        foreach ($data['edits'] ?? [] as $index => $fields) {
            if (is_numeric($index) && is_array($fields)) {
                $edits[(int) $index] = array_map(fn ($value) => (string) ($value ?? ''), $fields);
            }
        }

        return [
            'area_code' => $data['area_code'] ?? null,
            'connection' => $this->connection($user, $data['connection_id'] ?? null),
            'edits' => $edits,
        ] + $this->extraOptions($request);
    }

    /** One this person may open — checked before the file is used up. */
    private function connection(User $user, ?int $id): ?Connection
    {
        if (! $id) {
            return null;
        }

        $connection = Connection::query()->where('tenant_id', $user->tenant_id)->find($id);

        if (! $connection || ! $user->canAccessConnection($connection)) {
            throw ValidationException::withMessages(['connection_id' => __('access.connection_forbidden')]);
        }

        return $connection;
    }
}
