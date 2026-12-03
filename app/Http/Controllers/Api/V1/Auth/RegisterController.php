<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Auth\RegisterRequest;
use App\Http\Requests\Api\V1\Auth\ResendRegistrationRequest;
use App\Http\Requests\Api\V1\Auth\VerifyRegistrationRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\Auth\RegistrationService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Spec: specs-php/01-registration/spec.md
 *
 * The controller stays thin: validate, delegate, choose a status code. All the
 * rules live in RegistrationService and OtpChallengeService.
 */
class RegisterController extends Controller
{
    public function __construct(private readonly RegistrationService $registration) {}

    /**
     * POST /api/v1/auth/register
     *
     * 201 when the account is active immediately, 202 when a code was sent,
     * 409 when the address is already registered.
     */
    public function store(RegisterRequest $request): JsonResponse
    {
        ['email' => $email, 'password' => $password] = $request->validated();

        if (User::query()->where('email', $email)->exists()) {
            return $this->emailAlreadyRegistered();
        }

        try {
            $outcome = $this->registration->register($email, $password);
        } catch (UniqueConstraintViolationException) {
            // Two simultaneous requests can both pass the check above; the
            // unique index is what actually decides, so the race ends here.
            return $this->emailAlreadyRegistered();
        }

        if ($outcome->requiresVerification()) {
            return response()->json([
                'data' => [
                    'attemptId' => $outcome->challenge->id,
                    'verificationRequired' => true,
                ],
            ], Response::HTTP_ACCEPTED);
        }

        return UserResource::make($outcome->user)
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * How a duplicate address is answered.
     *
     * By default a 409, worded so that it only admits the address is taken -
     * never whether that account is pending, active or blocked.
     *
     * Where the configured enumeration policy forbids even that much, the
     * answer becomes the one a fresh registration would have produced. That is
     * only possible while verification is enabled, because only then does the
     * success response carry no account data; see config/verification.php.
     */
    private function emailAlreadyRegistered(): JsonResponse
    {
        // Spec 01 section 5: the outcome is logged, the address is not.
        Log::info('registration.rejected', ['reason' => 'EMAIL_ALREADY_REGISTERED']);

        $hideDuplicates = ! config('verification.enumeration.reveal_duplicate_email')
            && config('verification.registration.enabled');

        if ($hideDuplicates) {
            return response()->json([
                'data' => [
                    // Opaque and inert: no account, no challenge, no mail. It
                    // fails verification exactly as an expired one would.
                    'attemptId' => (string) Str::uuid(),
                    'verificationRequired' => true,
                ],
            ], Response::HTTP_ACCEPTED);
        }

        return response()->json([
            'error' => [
                'code' => 'EMAIL_ALREADY_REGISTERED',
                'message' => 'This email address cannot be used.',
            ],
        ], Response::HTTP_CONFLICT);
    }

    /**
     * POST /api/v1/auth/register/verify
     *
     * 200 with the activated user. No session is established.
     */
    public function verify(VerifyRegistrationRequest $request): JsonResponse
    {
        ['attemptId' => $attemptId, 'otpCode' => $otpCode] = $request->validated();

        // ChallengeException is rendered as 422 by bootstrap/app.php, so there is
        // nothing to catch here.
        $user = $this->registration->verify($attemptId, $otpCode);

        return UserResource::make($user)->response();
    }

    /**
     * POST /api/v1/auth/register/resend
     *
     * Always 202, whether or not the attempt exists (spec 01 section 3.3).
     */
    public function resend(ResendRegistrationRequest $request): JsonResponse
    {
        // ResendCooldownException is rendered as 429 with a Retry-After header.
        $this->registration->resend($request->validated('attemptId'));

        return response()->json([
            'data' => ['message' => 'If the attempt is still pending, a new code has been sent.'],
        ], Response::HTTP_ACCEPTED);
    }
}
