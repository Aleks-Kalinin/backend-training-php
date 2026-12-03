<?php

use App\Exceptions\Auth\ChallengeException;
use App\Exceptions\Auth\ResendCooldownException;
use App\Exceptions\InvalidPayloadException;
use App\Exceptions\MalformedRequestException;
use App\Exceptions\ResourceConflictException;
use App\Http\Middleware\EnsureJsonBodyIsWellFormed;
use App\Http\Middleware\EnsurePermission;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        apiPrefix: 'api/v1',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // EnsureJsonBodyIsWellFormed runs before routing-level validation so
        // that an unreadable body is reported as such (400) instead of as
        // missing fields (422).
        //
        // Cookies and sessions follow it, because /api/v1 is a first-party,
        // cookie-authenticated surface: spec 04 section 2.2 authenticates with
        // Laravel's session guard, and spec 02 section 3.2 requires an
        // authenticated session on every management route. Without
        // StartSession the `auth` middleware has no session to read.
        $middleware->api(prepend: [
            EnsureJsonBodyIsWellFormed::class,
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartSession::class,
        ]);

        // CSRF is attached per route group rather than to the whole API, so
        // the public registration endpoints of spec 01 keep their current
        // contract. The administrative, cookie-authenticated groups opt in
        // with `csrf` (spec 00 section 6, spec 04 section 3).
        //
        // Route-level RBAC: `permission:<key>` or `permission:<key>,<action>`
        // (spec 02 section 3.1).
        $middleware->alias([
            'permission' => EnsurePermission::class,
            'csrf' => PreventRequestForgery::class,
        ]);

        // Authorize before route model binding resolves, so an unauthorized
        // caller cannot learn which entity IDs exist from a 404 that arrives
        // ahead of the 403. SubstituteBindings is in Laravel's priority list
        // and EnsurePermission is not, so without this it would win.
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsurePermission::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // One JSON error shape for the whole API:
        //
        //   { "error": { "code": "...", "message": "...", "details": { ... } } }
        //
        // `code` is stable and machine-readable; `message` is for humans and must
        // never leak account existence, secrets or stack traces.
        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $request->is('api/*') && ! $request->expectsJson()) {
                return null;
            }

            [$status, $code, $message, $details, $headers] = match (true) {
                $e instanceof MalformedRequestException => [
                    Response::HTTP_BAD_REQUEST,
                    MalformedRequestException::ERROR_CODE,
                    $e->getMessage(),
                    null,
                    [],
                ],
                $e instanceof InvalidPayloadException => [
                    Response::HTTP_BAD_REQUEST,
                    InvalidPayloadException::ERROR_CODE,
                    $e->getMessage(),
                    $e->details ?: null,
                    [],
                ],
                $e instanceof ResourceConflictException => [
                    Response::HTTP_CONFLICT,
                    $e->errorCode,
                    $e->getMessage(),
                    null,
                    [],
                ],
                $e instanceof ValidationException => [
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                    'VALIDATION_FAILED',
                    'The given data was invalid.',
                    $e->errors(),
                    [],
                ],
                $e instanceof ChallengeException => [
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                    $e->errorCode,
                    $e->getMessage(),
                    null,
                    [],
                ],
                $e instanceof ResendCooldownException => [
                    Response::HTTP_TOO_MANY_REQUESTS,
                    'RESEND_COOLDOWN',
                    $e->getMessage(),
                    null,
                    ['Retry-After' => (string) $e->retryAfterSeconds],
                ],
                $e instanceof TooManyRequestsHttpException => [
                    Response::HTTP_TOO_MANY_REQUESTS,
                    'TOO_MANY_REQUESTS',
                    'Too many requests. Try again later.',
                    null,
                    $e->getHeaders(),
                ],
                $e instanceof AuthenticationException => [
                    Response::HTTP_UNAUTHORIZED,
                    'UNAUTHENTICATED',
                    'Authentication is required.',
                    null,
                    [],
                ],
                // A stale or missing CSRF token, which Laravel's handler also
                // turns into an HttpException before callbacks run.
                $e instanceof TokenMismatchException,
                $e instanceof HttpExceptionInterface && $e->getStatusCode() === 419 => [
                    419,
                    'CSRF_TOKEN_MISMATCH',
                    'The CSRF token is missing or stale.',
                    null,
                    [],
                ],
                // Laravel's handler rewrites an AuthorizationException into
                // an AccessDeniedHttpException before render callbacks run, so
                // both shapes have to be matched to keep one 403 code.
                $e instanceof AuthorizationException,
                $e instanceof AccessDeniedHttpException => [
                    Response::HTTP_FORBIDDEN,
                    'FORBIDDEN',
                    'This action is not allowed.',
                    null,
                    [],
                ],
                $e instanceof ModelNotFoundException,
                $e instanceof NotFoundHttpException => [
                    Response::HTTP_NOT_FOUND,
                    'NOT_FOUND',
                    'The requested resource was not found.',
                    null,
                    [],
                ],
                $e instanceof HttpExceptionInterface => [
                    $e->getStatusCode(),
                    'HTTP_ERROR',
                    $e->getMessage() ?: 'Request failed.',
                    null,
                    $e->getHeaders(),
                ],
                default => [
                    Response::HTTP_INTERNAL_SERVER_ERROR,
                    'SERVER_ERROR',
                    config('app.debug') ? $e->getMessage() : 'An unexpected error occurred.',
                    null,
                    [],
                ],
            };

            $payload = ['error' => array_filter([
                'code' => $code,
                'message' => $message,
                'details' => $details,
            ], static fn ($value) => $value !== null)];

            return response()->json($payload, $status, $headers);
        });
    })->create();
