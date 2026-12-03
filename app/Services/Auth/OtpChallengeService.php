<?php

namespace App\Services\Auth;

use App\Enums\ChallengePurpose;
use App\Exceptions\Auth\ChallengeException;
use App\Exceptions\Auth\ResendCooldownException;
use App\Mail\VerificationCodeMail;
use App\Models\User;
use App\Models\VerificationChallenge;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Issues, verifies and resends one-time codes.
 *
 * Rules this class is responsible for (spec 01 section 3.1):
 *  - the plaintext code leaves this class exactly once, towards the mailer;
 *  - only a hash is persisted;
 *  - a challenge is consumed atomically, so two simultaneous correct submissions
 *    can never both succeed;
 *  - nothing here is ever written to the log.
 */
class OtpChallengeService
{
    /**
     * Create a challenge for the user and queue the email carrying the code.
     *
     * Any previously open challenge for the same user and purpose is invalidated
     * so that only the newest code works.
     */
    public function issue(User $user, ChallengePurpose $purpose): VerificationChallenge
    {
        $code = $this->generateCode();

        $challenge = DB::transaction(function () use ($user, $purpose, $code): VerificationChallenge {
            // Only the newest code may work: close every other open challenge
            // for this user and purpose.
            VerificationChallenge::query()
                ->where('user_id', $user->id)
                ->where('purpose', $purpose)
                ->whereNull('consumed_at')
                ->update(['consumed_at' => now()]);

            return VerificationChallenge::create([
                'user_id' => $user->id,
                'purpose' => $purpose,
                // The hash, never the code itself.
                'code_hash' => Hash::make($code),
                'attempts' => 0,
                'expires_at' => now()->addSeconds((int) config('verification.otp.ttl')),
                'last_sent_at' => now(),
            ]);
        });

        $this->send($user, $challenge, $code);

        return $challenge;
    }

    /**
     * Validate a submitted code and consume the challenge in one go.
     *
     * Callers that have nothing else to commit alongside the consumption use
     * this. A caller that must commit its own work together with the
     * consumption - registration activates the account, for instance - calls
     * solve() first and then consume() inside its own transaction.
     *
     * @throws ChallengeException on an unknown, expired, consumed, wrong-purpose
     *                            or incorrect code - all of which must look the
     *                            same from the outside.
     */
    public function verify(string $challengeId, string $code, ChallengePurpose $purpose): VerificationChallenge
    {
        $challenge = $this->solve($challengeId, $code, $purpose);

        return DB::transaction(fn (): VerificationChallenge => $this->consume($challenge));
    }

    /**
     * Check a submitted code without consuming the challenge.
     *
     * Deliberately NOT wrapped in a transaction: a wrong code increments
     * `attempts`, and that increment has to survive the exception thrown right
     * after it. Rolling it back would make the 5-attempt limit unenforceable.
     *
     * @throws ChallengeException
     */
    public function solve(string $challengeId, string $code, ChallengePurpose $purpose): VerificationChallenge
    {
        $challenge = VerificationChallenge::query()
            ->whereKey($challengeId)
            ->where('purpose', $purpose)
            ->first();

        // "Unknown" and "expired" must be indistinguishable from the outside.
        if ($challenge === null) {
            throw ChallengeException::invalid();
        }

        if (! $challenge->isUsable()) {
            throw $challenge->hasAttemptsLeft()
                ? ChallengeException::invalid()
                : ChallengeException::attemptsExhausted();
        }

        if (! Hash::check($code, $challenge->code_hash)) {
            $challenge->increment('attempts');

            throw ChallengeException::invalid();
        }

        return $challenge;
    }

    /**
     * Claim the challenge for single use.
     *
     * The conditional update is what makes it single-use: two parallel requests
     * carrying the same correct code both reach this point, and exactly one of
     * them updates a row.
     *
     * @throws ChallengeException when another request got there first
     */
    public function consume(VerificationChallenge $challenge): VerificationChallenge
    {
        $claimed = VerificationChallenge::query()
            ->whereKey($challenge->getKey())
            ->whereNull('consumed_at')
            ->update(['consumed_at' => now()]);

        if ($claimed === 0) {
            throw ChallengeException::invalid();
        }

        return $challenge->refresh();
    }

    /**
     * Rotate the code of an existing attempt and send it.
     *
     * The challenge keeps its id. An attempt spans its resends: the client only
     * ever knows the attemptId it was handed at registration, and /resend
     * returns a deliberately generic body it could not learn a new one from
     * (spec 01 section 3.3). Issuing a replacement row instead would leave the
     * caller holding an identifier that no longer verifies.
     *
     * An expired challenge, or one whose attempts are used up, may still be
     * resent: a fresh code is exactly the documented remedy for both, which is
     * why the new code comes with a full expiry window and a reset attempt
     * counter. The cooldown and the per-IP/per-attempt resend limits are what
     * bound the guessing budget. A consumed challenge may not be resent - that
     * flow is finished.
     *
     * @throws ResendCooldownException when called inside the cooldown window
     * @throws ChallengeException when the challenge is no longer usable
     */
    public function resend(VerificationChallenge $challenge): VerificationChallenge
    {
        $remaining = $challenge->resendCooldownRemaining();

        if ($remaining > 0) {
            throw new ResendCooldownException($remaining);
        }

        if ($challenge->isConsumed()) {
            throw ChallengeException::invalid();
        }

        $code = $this->generateCode();

        // Overwriting code_hash is what invalidates the previous code: only the
        // newest one can ever verify.
        $challenge->code_hash = Hash::make($code);
        $challenge->attempts = 0;
        $challenge->expires_at = now()->addSeconds((int) config('verification.otp.ttl'));
        $challenge->last_sent_at = now();
        $challenge->save();

        $this->send($challenge->user, $challenge, $code);

        return $challenge;
    }

    /**
     * Queue the mail and record the outcome. The code is passed by value and is
     * never stored on this object.
     */
    protected function send(User $user, VerificationChallenge $challenge, string $code): void
    {
        Mail::to($user->email)->queue(new VerificationCodeMail($code, $challenge->purpose));

        // Dispatch status is logged; the code is not (spec 01 section 5).
        Log::info('verification.code.queued', [
            'userId' => $user->id,
            'challengeId' => $challenge->id,
            'purpose' => $challenge->purpose?->value,
        ]);
    }

    /**
     * @return string exactly config('verification.otp.length') digits, leading
     *                zeros included, e.g. "043180"
     */
    protected function generateCode(): string
    {
        $length = (int) config('verification.otp.length');

        // random_int() is cryptographically secure; rand()/mt_rand() are not.
        $code = random_int(0, (10 ** $length) - 1);

        return str_pad((string) $code, $length, '0', STR_PAD_LEFT);
    }
}
