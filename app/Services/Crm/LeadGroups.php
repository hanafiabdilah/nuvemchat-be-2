<?php

namespace App\Services\Crm;

use App\Models\Lead;
use App\Models\LeadGroup;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Groups of leads. A lead is in at most one; a group is the workspace's, and
 * deleting it leaves its leads ungrouped.
 */
final class LeadGroups
{
    /**
     * The group a lead form asked for: an existing one by id, or one typed by
     * name — reused when the workspace already has a group called that
     * (case ignored), created otherwise.
     *
     * @param  array<string, mixed>  $data  validated `group_id` / `group_name`
     */
    public static function resolve(int $tenantId, array $data, ?User $actor): ?int
    {
        $name = trim((string) ($data['group_name'] ?? ''));

        if ($name !== '') {
            return self::named($tenantId, $name, $actor)->id;
        }

        return isset($data['group_id']) ? (int) $data['group_id'] : null;
    }

    public static function named(int $tenantId, string $name, ?User $actor): LeadGroup
    {
        $name = mb_substr(trim($name), 0, 255);

        return LeadGroup::query()
            ->where('tenant_id', $tenantId)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->first()
            ?? LeadGroup::create(['tenant_id' => $tenantId, 'name' => $name, 'owner_user_id' => $actor?->id]);
    }

    /** Its leads stay, without a group. */
    public static function delete(LeadGroup $group): void
    {
        DB::transaction(function () use ($group) {
            Lead::query()->where('group_id', $group->id)->update(['group_id' => null]);
            $group->delete();
        });
    }
}
