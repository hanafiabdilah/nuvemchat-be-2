<?php

namespace App\Services\Crm;

use App\Models\CrmTask;
use Illuminate\Support\Collection;

/**
 * "Próxima tarefa" on the CRM lists: for each row on the page, the open task
 * that comes next — the earliest due date, a task with no date after every
 * dated one.
 *
 * Read for the page in one query rather than per row. A lead's tasks are the
 * ones filed on the lead; a customer's are every task about that person
 * (CrmTask::customer_id), which includes the ones on their leads and deals.
 */
final class NextTasks
{
    /**
     * @param  Collection<int, int>|array<int, int>  $leadIds
     * @return array<int, array<string, mixed>> lead id => task
     */
    public static function forLeads(Collection|array $leadIds): array
    {
        $ids = collect($leadIds)->filter()->unique()->values();

        if ($ids->isEmpty()) {
            return [];
        }

        return self::first(
            CrmTask::query()->where('subject_type', 'lead')->whereIn('subject_id', $ids),
            'subject_id',
        );
    }

    /**
     * @param  Collection<int, int>|array<int, int>  $customerIds
     * @return array<int, array<string, mixed>> customer id => task
     */
    public static function forCustomers(Collection|array $customerIds): array
    {
        $ids = collect($customerIds)->filter()->unique()->values();

        if ($ids->isEmpty()) {
            return [];
        }

        return self::first(CrmTask::query()->whereIn('customer_id', $ids), 'customer_id');
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Builder<CrmTask>  $query
     * @return array<int, array<string, mixed>>
     */
    private static function first($query, string $key): array
    {
        return $query
            ->whereNull('completed_at')
            ->orderByRaw('due_at IS NULL')
            ->orderBy('due_at')
            ->orderBy('id')
            ->get(['id', 'title', 'due_at', 'completed_at', $key])
            ->groupBy($key)
            ->map(fn (Collection $tasks) => self::present($tasks->first()))
            ->all();
    }

    /** @return array<string, mixed> */
    public static function present(CrmTask $task): array
    {
        return [
            'id' => $task->id,
            'title' => $task->title,
            'due_at' => $task->due_at?->toIso8601String(),
            'overdue' => $task->due_at !== null && $task->due_at->isPast(),
        ];
    }
}
