<?php

namespace App\Services\Rbac;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The shape every policy mutation shares (spec 02 section 4):
 *
 *   1. apply the change in one transaction;
 *   2. invalidate the shared cache - after the commit, never inside it, so a
 *      reload on another instance cannot read uncommitted state;
 *   3. record the outcome, including whether the invalidation itself worked.
 *
 * It lives in a base class because step 2 is easy to forget, and forgetting it
 * does not fail loudly: the write succeeds and every instance quietly keeps
 * enforcing the previous policy until the TTL expires.
 */
abstract class PolicyMutator
{
    public function __construct(
        protected readonly AuthorizationService $authorization,
        protected readonly RbacAuditLogger $audit,
    ) {}

    /**
     * @template TResult
     *
     * @param  callable(): TResult  $mutation
     * @return TResult
     */
    protected function mutate(string $operation, string $targetType, callable $mutation, ?string $targetId = null): mixed
    {
        try {
            $result = DB::transaction($mutation);
        } catch (Throwable $e) {
            $this->audit->failed($operation, $targetType, $targetId, $e);

            throw $e;
        }

        $invalidated = $this->authorization->invalidate();

        $this->audit->succeeded(
            $operation,
            $targetType,
            $result instanceof Model ? (string) $result->getKey() : $targetId,
            $invalidated,
        );

        return $result;
    }
}
