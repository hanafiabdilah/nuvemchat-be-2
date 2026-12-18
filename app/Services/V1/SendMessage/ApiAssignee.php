<?php

namespace App\Services\V1\SendMessage;

use App\Models\User;

/**
 * Who `assign_to` on POST /v1/send-message names: a workspace user, by id or
 * by e-mail, who has not been deactivated.
 *
 * Asked twice with the same answer — by the controller, so a typo is a 422
 * before anything reaches the customer, and by SentMessageRecorder, which
 * files the thread under that person once the channel has accepted the send.
 * The tenant is always the caller's, so an id from another workspace finds
 * nobody.
 */
final class ApiAssignee
{
    public static function resolve(int $tenantId, ?string $value): ?User
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        $query = User::where('tenant_id', $tenantId)->whereNull('deactivated_at');

        if (ctype_digit($value)) {
            return $query->find((int) $value);
        }

        return $query->whereRaw('lower(email) = ?', [mb_strtolower($value)])->first();
    }
}
