<?php

namespace App\Services\Rbac;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The audit trail for policy changes (spec 02 section 6).
 *
 * Exactly five things are recorded: actor ID, operation, target entity
 * type/ID, status, and the cache invalidation/reload outcome. Payloads, names
 * and field policies are deliberately absent - section 6 forbids logging
 * sensitive field values, and the safest reading of that is to log
 * identifiers only and let the database hold the rest.
 */
class RbacAuditLogger
{
    public function succeeded(string $operation, string $targetType, ?string $targetId, bool $cacheInvalidated): void
    {
        Log::info('rbac.policy_changed', [
            'actorId' => Auth::id(),
            'operation' => $operation,
            'targetType' => $targetType,
            'targetId' => $targetId,
            'status' => 'OK',
            'cacheInvalidation' => $cacheInvalidated ? 'OK' : 'FAILED',
        ]);
    }

    public function failed(string $operation, string $targetType, ?string $targetId, Throwable $e): void
    {
        Log::warning('rbac.policy_change_failed', [
            'actorId' => Auth::id(),
            'operation' => $operation,
            'targetType' => $targetType,
            'targetId' => $targetId,
            'status' => 'FAILED',
            'reason' => $e::class,
        ]);
    }
}
