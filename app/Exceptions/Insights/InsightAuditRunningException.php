<?php

namespace App\Exceptions\Insights;

use App\Exceptions\UserFacingException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A workspace runs one "Analisar agora" at a time. The response carries the
 * running one's id, so the page can take the person to it instead of only
 * saying no.
 */
class InsightAuditRunningException extends UserFacingException
{
    public function __construct(string $message, public readonly int $auditId)
    {
        parent::__construct($message, 409, 'insights_audit_running');
    }

    public function render(Request $request): ?JsonResponse
    {
        return $request->expectsJson() ? $this->toResponse(['audit_id' => $this->auditId]) : null;
    }
}
