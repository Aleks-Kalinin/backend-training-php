<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Rbac\AuthorizationService;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route-level RBAC (spec 02 section 3.1: "Use Laravel policies/Gates or
 * permission middleware as the integration point").
 *
 *     Route::get('/admin/users', ...)->middleware('permission:users.list.admin');
 *     Route::put('/admin/rbac/roles/{role}', ...)->middleware('permission:rbac.admin,update');
 *
 * Omit the action and the check asks only whether the caller holds the
 * permission at all. An unknown permission is denied, not ignored.
 */
class EnsurePermission
{
    public function __construct(private readonly AuthorizationService $authorization) {}

    public function handle(Request $request, Closure $next, string $permission, ?string $action = null): Response
    {
        $user = $request->user();

        if ($user === null) {
            // 401, not 403: there is no identity to judge yet (spec 04 2.2).
            throw new AuthenticationException;
        }

        if ($this->authorization->denies($user, $permission, $action)) {
            // Section 6: the actor and the attempt are logged, never the body.
            Log::info('rbac.access_denied', [
                'actorId' => $user instanceof User ? $user->id : null,
                'permission' => $permission,
                'action' => $action,
                'route' => $request->route()?->uri(),
                'status' => Response::HTTP_FORBIDDEN,
            ]);

            throw new AuthorizationException;
        }

        return $next($request);
    }
}
