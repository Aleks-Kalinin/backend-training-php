<?php

namespace App\Services\Auth;

use App\Enums\ChallengePurpose;
use App\Enums\UserStatus;
use App\Exceptions\Auth\ChallengeException;
use App\Models\User;
use App\Models\VerificationChallenge;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The registration flow of spec 01 section 3.1, minus the HTTP concerns.
 */
class RegistrationService
{
    public function __construct(private readonly OtpChallengeService $challenges) {}

    /**
     * Create the account, plus a verification challenge when verification is on.
     *
     * $email arrives already normalized from the Form Request.
     */
    public function register(string $email, string $password): RegistrationOutcome
    {
        $verificationRequired = (bool) config('verification.registration.enabled');

        $user = DB::transaction(function () use ($email, $password, $verificationRequired): User {
            $user = new User;

            $user->email = $email;
            // The 'password' cast hashes this on the way in.
            $user->password = $password;
            // Assigned explicitly: `status` is not fillable, so no request body
            // can ever reach it (spec 01 section 3.1).
            $user->status = $verificationRequired ? UserStatus::Pending : UserStatus::Active;
            $user->email_verified_at = $verificationRequired ? null : now();

            $user->save();

            return $user;
        });

        // The mail is queued, so the challenge is issued only once the user row
        // is committed - a worker must never pick the job up before the row it
        // depends on exists (spec 00 section 4).
        $challenge = $verificationRequired
            ? $this->challenges->issue($user, ChallengePurpose::Registration)
            : null;

        Log::info('registration.created', [
            'userId' => $user->id,
            'verificationRequired' => $verificationRequired,
        ]);

        if (! $verificationRequired) {
            $this->loginIfConfigured($user);
        }

        return new RegistrationOutcome($user, $challenge);
    }

    /**
     * Verify a pending registration and activate the account.
     *
     * Activation and challenge consumption land in the same transaction.
     */
    public function verify(string $attemptId, string $otpCode): User
    {
        try {
            // Outside the transaction on purpose: a failed attempt must be
            // counted even though the call ends in an exception.
            $challenge = $this->challenges->solve($attemptId, $otpCode, ChallengePurpose::Registration);

            $user = DB::transaction(function () use ($challenge): User {
                $this->challenges->consume($challenge);

                $user = $challenge->user()->lockForUpdate()->first();

                // Only a Pending account becomes Active. A blocked, deleting or
                // deleted one must never be revived by an old code; an already
                // active one has nothing left to verify.
                if ($user === null || $user->status !== UserStatus::Pending) {
                    throw ChallengeException::invalid();
                }

                $user->status = UserStatus::Active;
                $user->email_verified_at = now();
                $user->save();

                return $user;
            });
        } catch (ChallengeException $e) {
            // Spec 01 section 5: failed verifications are an outcome too. The
            // attemptId is opaque; the submitted code never appears here.
            Log::info('registration.verification.failed', [
                'attemptId' => $attemptId,
                'reason' => $e->errorCode,
            ]);

            throw $e;
        }

        Log::info('registration.verification.succeeded', ['userId' => $user->id]);

        // Spec 01 section 3.2: no session unless the app is configured for it.
        $this->loginIfConfigured($user);

        return $user;
    }

    /**
     * Resend the code for a pending attempt.
     *
     * Returns null when the attempt is unknown: the controller answers with the
     * same generic response either way, so that /resend cannot be used to probe
     * which attemptIds exist (spec 01 section 3.3).
     */
    public function resend(string $attemptId): ?VerificationChallenge
    {
        $challenge = VerificationChallenge::query()
            ->whereKey($attemptId)
            ->where('purpose', ChallengePurpose::Registration)
            ->whereNull('consumed_at')
            ->first();

        if ($challenge === null) {
            // Logged server-side, where it is useful; the caller still gets the
            // same generic answer as a pending attempt.
            Log::info('registration.resend.ignored', ['attemptId' => $attemptId]);

            return null;
        }

        return $this->challenges->resend($challenge);
    }

    /**
     * Spec 01 sections 3.1 and 3.2: never a silent login. This only ever does
     * anything when the application explicitly asks for it.
     */
    private function loginIfConfigured(User $user): void
    {
        if (config('verification.login_after_registration')) {
            Auth::login($user);
        }
    }
}
