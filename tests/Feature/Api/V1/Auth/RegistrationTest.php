<?php

namespace Tests\Feature\Api\V1\Auth;

use App\Enums\ChallengePurpose;
use App\Enums\UserStatus;
use App\Mail\VerificationCodeMail;
use App\Models\User;
use App\Models\VerificationChallenge;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Spec: specs-php/01-registration/spec.md
 */
class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Verification is off by default; the tests that need it turn it on.
        config()->set('verification.registration.enabled', false);
    }

    private function validPayload(array $overrides = []): array
    {
        return array_merge([
            'email' => 'ada@example.com',
            'password' => 'Str0ng-Passw0rd!',
        ], $overrides);
    }

    /**
     * Register with verification on and return [attemptId, plaintext code].
     *
     * The code is read back from the queued mailable - it exists nowhere else,
     * which is exactly the point.
     *
     * @return array{0: string, 1: string}
     */
    private function registerAwaitingVerification(array $overrides = []): array
    {
        $response = $this->postJson('/api/v1/auth/register', $this->validPayload($overrides));

        $response->assertAccepted();

        return [$response->json('data.attemptId'), $this->lastQueuedCode()];
    }

    private function lastQueuedCode(): string
    {
        $mailables = Mail::queued(VerificationCodeMail::class);

        $this->assertNotEmpty($mailables, 'No verification mail was queued.');

        return $mailables->last()->code;
    }

    /**
     * Any six-digit string other than the real one.
     */
    private function wrongCode(string $code): string
    {
        return $code === '000000' ? '111111' : '000000';
    }

    // --- Verification disabled -------------------------------------------------

    public function test_it_creates_an_active_user_and_returns_201(): void
    {
        $response = $this->postJson('/api/v1/auth/register', $this->validPayload());

        $response
            ->assertCreated()
            ->assertJsonPath('data.email', 'ada@example.com')
            ->assertJsonPath('data.status', UserStatus::Active->value)
            ->assertJsonStructure(['data' => ['id', 'email', 'status', 'createdAt']]);

        $user = User::firstWhere('email', 'ada@example.com');

        $this->assertNotNull($user);
        $this->assertSame(UserStatus::Active, $user->status);
        $this->assertNotSame('Str0ng-Passw0rd!', $user->password, 'The password must be hashed.');
    }

    public function test_it_does_not_establish_a_session_after_registration(): void
    {
        $this->postJson('/api/v1/auth/register', $this->validPayload())->assertCreated();

        // Spec 01 section 3.1: no silent login unless explicitly configured.
        $this->assertGuest();
    }

    public function test_it_normalizes_the_email_before_storing_it(): void
    {
        $this->postJson('/api/v1/auth/register', $this->validPayload([
            'email' => '  ADA@Example.COM  ',
        ]))
            ->assertCreated()
            ->assertJsonPath('data.email', 'ada@example.com');

        $this->assertDatabaseHas('users', ['email' => 'ada@example.com']);
        $this->assertSame(1, User::query()->count());
    }

    public function test_it_returns_409_for_an_already_registered_email(): void
    {
        $this->postJson('/api/v1/auth/register', $this->validPayload())->assertCreated();

        // A differently-cased address is the same address.
        $this->postJson('/api/v1/auth/register', $this->validPayload([
            'email' => 'Ada@Example.com',
        ]))
            ->assertConflict()
            ->assertJsonPath('error.code', 'EMAIL_ALREADY_REGISTERED');

        $this->assertSame(1, User::query()->count());
    }

    public function test_it_ignores_client_supplied_status_and_role_fields(): void
    {
        config()->set('verification.registration.enabled', true);
        Mail::fake();

        $this->postJson('/api/v1/auth/register', $this->validPayload([
            'id' => 'f0000000-0000-4000-8000-000000000000',
            'status' => UserStatus::Active->value,
            'role' => 'admin',
            'email_verified_at' => now()->toIso8601String(),
        ]))->assertAccepted();

        $user = User::firstWhere('email', 'ada@example.com');

        // The account state is the server's decision, never the client's.
        $this->assertSame(UserStatus::Pending, $user->status);
        $this->assertNull($user->email_verified_at);
        $this->assertNotSame('f0000000-0000-4000-8000-000000000000', $user->id);
    }

    public function test_it_returns_422_for_a_password_that_fails_the_policy(): void
    {
        $this->postJson('/api/v1/auth/register', $this->validPayload(['password' => 'short']))
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_FAILED')
            ->assertJsonStructure(['error' => ['details' => ['password']]]);

        $this->assertDatabaseCount('users', 0);
    }

    public function test_it_returns_422_for_a_malformed_email(): void
    {
        $this->postJson('/api/v1/auth/register', $this->validPayload(['email' => 'not-an-email']))
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_FAILED')
            ->assertJsonStructure(['error' => ['details' => ['email']]]);

        $this->assertDatabaseCount('users', 0);
    }

    // --- Verification enabled --------------------------------------------------

    public function test_it_creates_a_pending_user_and_returns_202_with_an_attempt_id(): void
    {
        config()->set('verification.registration.enabled', true);
        Mail::fake();

        $response = $this->postJson('/api/v1/auth/register', $this->validPayload());

        $response
            ->assertAccepted()
            ->assertJsonPath('data.verificationRequired', true)
            ->assertJsonStructure(['data' => ['attemptId', 'verificationRequired']]);

        $attemptId = $response->json('data.attemptId');
        $this->assertTrue(Str::isUuid($attemptId));

        $user = User::firstWhere('email', 'ada@example.com');
        $this->assertSame(UserStatus::Pending, $user->status);
        $this->assertNull($user->email_verified_at);

        Mail::assertQueuedCount(1);
        Mail::assertQueued(
            VerificationCodeMail::class,
            fn (VerificationCodeMail $mail) => $mail->purpose === ChallengePurpose::Registration
        );

        $challenge = VerificationChallenge::findOrFail($attemptId);
        $code = $this->lastQueuedCode();

        $this->assertMatchesRegularExpression('/^[0-9]{6}$/', $code);
        $this->assertStringNotContainsString($code, $challenge->code_hash, 'Only a hash of the code may be stored.');
        $this->assertSame($user->id, $challenge->user_id);
        $this->assertNull($challenge->consumed_at);
    }

    public function test_it_activates_the_account_on_a_correct_code(): void
    {
        config()->set('verification.registration.enabled', true);
        Mail::fake();

        [$attemptId, $code] = $this->registerAwaitingVerification();

        $this->postJson('/api/v1/auth/register/verify', [
            'attemptId' => $attemptId,
            'otpCode' => $code,
        ])
            ->assertOk()
            ->assertJsonPath('data.email', 'ada@example.com')
            ->assertJsonPath('data.status', UserStatus::Active->value);

        $user = User::firstWhere('email', 'ada@example.com');
        $this->assertSame(UserStatus::Active, $user->status);
        $this->assertNotNull($user->email_verified_at);

        $this->assertNotNull(VerificationChallenge::findOrFail($attemptId)->consumed_at);

        // Spec 01 section 3.2: verification alone does not log anyone in.
        $this->assertGuest();
    }

    public function test_it_returns_422_for_an_incorrect_code_and_counts_the_attempt(): void
    {
        config()->set('verification.registration.enabled', true);
        Mail::fake();

        [$attemptId, $code] = $this->registerAwaitingVerification();

        $this->postJson('/api/v1/auth/register/verify', [
            'attemptId' => $attemptId,
            'otpCode' => $this->wrongCode($code),
        ])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'CHALLENGE_INVALID');

        $challenge = VerificationChallenge::findOrFail($attemptId);

        $this->assertSame(1, $challenge->attempts, 'A failed attempt must be recorded.');
        $this->assertNull($challenge->consumed_at);
        $this->assertSame(UserStatus::Pending, User::firstWhere('email', 'ada@example.com')->status);
    }

    public function test_it_returns_422_after_five_failed_attempts(): void
    {
        config()->set('verification.registration.enabled', true);
        Mail::fake();

        [$attemptId, $code] = $this->registerAwaitingVerification();
        $wrong = $this->wrongCode($code);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/register/verify', [
                'attemptId' => $attemptId,
                'otpCode' => $wrong,
            ])
                ->assertUnprocessable()
                ->assertJsonPath('error.code', 'CHALLENGE_INVALID');
        }

        // The sixth try fails even though the code is right.
        $this->postJson('/api/v1/auth/register/verify', [
            'attemptId' => $attemptId,
            'otpCode' => $code,
        ])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'CHALLENGE_ATTEMPTS_EXHAUSTED');

        $this->assertSame(UserStatus::Pending, User::firstWhere('email', 'ada@example.com')->status);
    }

    public function test_it_returns_422_for_an_expired_code(): void
    {
        config()->set('verification.registration.enabled', true);
        Mail::fake();

        [$attemptId, $code] = $this->registerAwaitingVerification();

        $this->travel(11)->minutes();

        $this->postJson('/api/v1/auth/register/verify', [
            'attemptId' => $attemptId,
            'otpCode' => $code,
        ])
            ->assertUnprocessable()
            // Expired looks exactly like unknown.
            ->assertJsonPath('error.code', 'CHALLENGE_INVALID');

        $this->assertSame(UserStatus::Pending, User::firstWhere('email', 'ada@example.com')->status);
    }

    public function test_it_rejects_a_code_that_was_already_used(): void
    {
        config()->set('verification.registration.enabled', true);
        Mail::fake();

        [$attemptId, $code] = $this->registerAwaitingVerification();

        $payload = ['attemptId' => $attemptId, 'otpCode' => $code];

        $this->postJson('/api/v1/auth/register/verify', $payload)->assertOk();

        $this->postJson('/api/v1/auth/register/verify', $payload)
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'CHALLENGE_INVALID');
    }

    public function test_it_returns_422_for_an_unknown_attempt_id(): void
    {
        $this->postJson('/api/v1/auth/register/verify', [
            'attemptId' => (string) Str::uuid(),
            'otpCode' => '123456',
        ])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'CHALLENGE_INVALID');
    }

    // --- Resend ----------------------------------------------------------------

    public function test_it_sends_a_new_code_and_invalidates_the_previous_one(): void
    {
        config()->set('verification.registration.enabled', true);
        Mail::fake();

        [$attemptId, $firstCode] = $this->registerAwaitingVerification();

        $this->travel(61)->seconds();

        $this->postJson('/api/v1/auth/register/resend', ['attemptId' => $attemptId])
            ->assertAccepted()
            // Generic body: it must not say whether the attempt existed.
            ->assertJsonMissingPath('data.attemptId');

        Mail::assertQueuedCount(2);

        $secondCode = $this->lastQueuedCode();
        $this->assertNotSame($firstCode, $secondCode);

        // The old code no longer verifies...
        $this->postJson('/api/v1/auth/register/verify', [
            'attemptId' => $attemptId,
            'otpCode' => $firstCode,
        ])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'CHALLENGE_INVALID');

        // ...and the new one does, under the SAME attemptId. That identifier is
        // the only one the client was ever given.
        $this->postJson('/api/v1/auth/register/verify', [
            'attemptId' => $attemptId,
            'otpCode' => $secondCode,
        ])->assertOk();

        $this->assertSame(UserStatus::Active, User::firstWhere('email', 'ada@example.com')->status);
        $this->assertSame(1, VerificationChallenge::query()->count(), 'A resend rotates the attempt, it does not fork it.');
    }

    public function test_it_lets_a_locked_out_attempt_start_over_after_a_resend(): void
    {
        config()->set('verification.registration.enabled', true);
        Mail::fake();

        [$attemptId, $code] = $this->registerAwaitingVerification();
        $wrong = $this->wrongCode($code);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/register/verify', [
                'attemptId' => $attemptId,
                'otpCode' => $wrong,
            ])->assertUnprocessable();
        }

        $this->postJson('/api/v1/auth/register/verify', ['attemptId' => $attemptId, 'otpCode' => $code])
            ->assertJsonPath('error.code', 'CHALLENGE_ATTEMPTS_EXHAUSTED');

        // "Request a new code" has to actually be a way out.
        $this->travel(61)->seconds();
        $this->postJson('/api/v1/auth/register/resend', ['attemptId' => $attemptId])->assertAccepted();

        $this->postJson('/api/v1/auth/register/verify', [
            'attemptId' => $attemptId,
            'otpCode' => $this->lastQueuedCode(),
        ])->assertOk();

        $this->assertSame(UserStatus::Active, User::firstWhere('email', 'ada@example.com')->status);
    }

    public function test_it_lets_an_expired_attempt_be_resent(): void
    {
        config()->set('verification.registration.enabled', true);
        Mail::fake();

        [$attemptId] = $this->registerAwaitingVerification();

        $this->travel(11)->minutes();

        $this->postJson('/api/v1/auth/register/resend', ['attemptId' => $attemptId])->assertAccepted();

        $this->postJson('/api/v1/auth/register/verify', [
            'attemptId' => $attemptId,
            'otpCode' => $this->lastQueuedCode(),
        ])->assertOk();
    }

    public function test_it_refuses_to_resend_a_completed_attempt(): void
    {
        config()->set('verification.registration.enabled', true);
        Mail::fake();

        [$attemptId, $code] = $this->registerAwaitingVerification();

        $this->postJson('/api/v1/auth/register/verify', ['attemptId' => $attemptId, 'otpCode' => $code])
            ->assertOk();

        $this->travel(61)->seconds();

        // Generic 202 either way, and no mail: a finished registration must not
        // keep a code channel open.
        $this->postJson('/api/v1/auth/register/resend', ['attemptId' => $attemptId])
            ->assertAccepted();

        Mail::assertQueuedCount(1);
    }

    public function test_it_returns_429_inside_the_resend_cooldown(): void
    {
        config()->set('verification.registration.enabled', true);
        Mail::fake();

        [$attemptId] = $this->registerAwaitingVerification();

        $response = $this->postJson('/api/v1/auth/register/resend', ['attemptId' => $attemptId]);

        $response
            ->assertTooManyRequests()
            ->assertJsonPath('error.code', 'RESEND_COOLDOWN')
            ->assertHeader('Retry-After');

        $this->assertGreaterThan(0, (int) $response->headers->get('Retry-After'));
        Mail::assertQueuedCount(1);
    }

    public function test_it_returns_202_for_an_unknown_attempt_id(): void
    {
        Mail::fake();

        // Enumeration resistance: an unknown attemptId looks exactly like a
        // pending one (spec 01 section 3.3).
        $this->postJson('/api/v1/auth/register/resend', ['attemptId' => (string) Str::uuid()])
            ->assertAccepted();

        Mail::assertNothingQueued();
    }

    // --- Malformed requests ----------------------------------------------------

    public function test_it_returns_400_for_a_body_that_is_not_valid_json(): void
    {
        $response = $this->call(
            'POST',
            '/api/v1/auth/register',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            content: '{"email": "ada@example.com", "password": '
        );

        $this->assertSame(400, $response->status());
        $this->assertSame('MALFORMED_REQUEST', $response->json('error.code'));

        // Not a 422 claiming the fields are missing: they may well have been
        // there, in a body the server could not read.
        $this->assertDatabaseCount('users', 0);
    }

    public function test_it_returns_400_for_a_json_body_that_is_not_an_object(): void
    {
        $response = $this->call(
            'POST',
            '/api/v1/auth/register',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            content: '"ada@example.com"'
        );

        $this->assertSame(400, $response->status());
        $this->assertSame('MALFORMED_REQUEST', $response->json('error.code'));
    }

    public function test_an_empty_body_is_a_validation_error_not_a_malformed_one(): void
    {
        $this->postJson('/api/v1/auth/register', [])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_FAILED');
    }

    // --- Enumeration policy ----------------------------------------------------

    public function test_it_hides_a_duplicate_email_when_the_enumeration_policy_requires_it(): void
    {
        config()->set('verification.registration.enabled', true);
        config()->set('verification.enumeration.reveal_duplicate_email', false);
        Mail::fake();

        $first = $this->postJson('/api/v1/auth/register', $this->validPayload())->assertAccepted();

        $second = $this->postJson('/api/v1/auth/register', $this->validPayload())->assertAccepted();

        // Structurally indistinguishable from the first registration.
        $this->assertSame(array_keys($first->json('data')), array_keys($second->json('data')));
        $this->assertTrue($second->json('data.verificationRequired'));
        $this->assertTrue(Str::isUuid($second->json('data.attemptId')));
        $this->assertNotSame($first->json('data.attemptId'), $second->json('data.attemptId'));

        // Nothing actually happened the second time.
        $this->assertSame(1, User::query()->count());
        $this->assertSame(1, VerificationChallenge::query()->count());
        Mail::assertQueuedCount(1);

        // And the handed-out identifier is inert.
        $this->postJson('/api/v1/auth/register/verify', [
            'attemptId' => $second->json('data.attemptId'),
            'otpCode' => '123456',
        ])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'CHALLENGE_INVALID');
    }

    public function test_it_falls_back_to_409_when_a_duplicate_cannot_be_hidden(): void
    {
        // Verification is off, so a successful registration returns the created
        // account - there is nothing truthful to answer a duplicate with.
        config()->set('verification.enumeration.reveal_duplicate_email', false);

        $this->postJson('/api/v1/auth/register', $this->validPayload())->assertCreated();

        $this->postJson('/api/v1/auth/register', $this->validPayload())
            ->assertConflict()
            ->assertJsonPath('error.code', 'EMAIL_ALREADY_REGISTERED');
    }

    // --- Audit logging ---------------------------------------------------------

    public function test_it_logs_a_failed_verification_without_the_submitted_code(): void
    {
        config()->set('verification.registration.enabled', true);
        Mail::fake();

        [$attemptId, $code] = $this->registerAwaitingVerification();
        $wrong = $this->wrongCode($code);

        // Spied from here, so only the verification attempt is observed.
        Log::spy();

        $this->postJson('/api/v1/auth/register/verify', [
            'attemptId' => $attemptId,
            'otpCode' => $wrong,
        ])->assertUnprocessable();

        Log::shouldHaveReceived('info')
            ->withArgs(function ($message, $context = []) use ($wrong, $attemptId) {
                return $message === 'registration.verification.failed'
                    && ($context['reason'] ?? null) === 'CHALLENGE_INVALID'
                    && ($context['attemptId'] ?? null) === $attemptId
                    // Spec 01 section 5: never the code itself.
                    && ! in_array($wrong, $context, true);
            })
            ->once();
    }

    public function test_it_logs_a_successful_verification(): void
    {
        config()->set('verification.registration.enabled', true);
        Mail::fake();

        [$attemptId, $code] = $this->registerAwaitingVerification();

        Log::spy();

        $this->postJson('/api/v1/auth/register/verify', [
            'attemptId' => $attemptId,
            'otpCode' => $code,
        ])->assertOk();

        $userId = User::firstWhere('email', 'ada@example.com')->id;

        Log::shouldHaveReceived('info')
            ->withArgs(fn ($message, $context = []) => $message === 'registration.verification.succeeded'
                && ($context['userId'] ?? null) === $userId)
            ->once();
    }

    // --- Throttling ------------------------------------------------------------

    public function test_it_returns_429_when_the_registration_rate_limit_is_exceeded(): void
    {
        // Remember that RateLimiter uses the cache store, which phpunit.xml sets
        // to "array" - so limits reset between tests on their own.
        $perIp = config('verification.rate_limits.register.per_ip');

        // Distinct addresses, so it is the per-IP limit that bites.
        for ($i = 0; $i < $perIp; $i++) {
            $this->postJson('/api/v1/auth/register', $this->validPayload([
                'email' => "user{$i}@example.com",
            ]))->assertCreated();
        }

        $this->postJson('/api/v1/auth/register', $this->validPayload([
            'email' => 'one-too-many@example.com',
        ]))
            ->assertTooManyRequests()
            ->assertJsonPath('error.code', 'TOO_MANY_REQUESTS');

        $this->assertDatabaseMissing('users', ['email' => 'one-too-many@example.com']);
    }

    public function test_it_returns_429_when_the_same_email_is_retried_too_often(): void
    {
        $perEmail = config('verification.rate_limits.register.per_email');

        $this->postJson('/api/v1/auth/register', $this->validPayload())->assertCreated();

        // The rest of that address's allowance is spent on 409s.
        for ($i = 1; $i < $perEmail; $i++) {
            $this->postJson('/api/v1/auth/register', $this->validPayload())->assertConflict();
        }

        $this->postJson('/api/v1/auth/register', $this->validPayload())
            ->assertTooManyRequests()
            ->assertJsonPath('error.code', 'TOO_MANY_REQUESTS');
    }
}
