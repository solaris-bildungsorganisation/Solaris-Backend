<?php

namespace Tests\Feature\Api\V1\Security;

use App\Models\AuthEvent;
use App\Models\User;
use App\Services\Auth\TwoFactorChallengeException;
use App\Services\Auth\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use RuntimeException;
use Tests\Concerns\InteractsWithRbac;
use Tests\Concerns\InteractsWithTwoFactor;
use Tests\TestCase;

/**
 * Security audit round 04 — regression tests for the fixes in Mohammad Khaddour's K1/K2 work.
 *
 *  R04-05  step-up / sensitive 2FA actions: wrong codes are limited per session (5 → session terminated).
 *  R04-08  TOTP replay guard and login-challenge consumption are atomic (cache locks).
 *  R04-09  the suite refuses to run on any database other than solaris_testing.
 *  + lockout started from the 2FA login challenge is written to auth_events (feeds SEC-06).
 */
class TwoFactorHardeningTest extends TestCase
{
    use InteractsWithRbac, InteractsWithTwoFactor, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
        $this->travelTo(now()->startOfMinute());
        // Isolate the lockout logic from the route throttle (the throttle itself is unchanged).
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    private function verifyCode(string $token, string $code): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token)->postJson('/api/v1/me/2fa/verify', ['code' => $code]);
    }

    /** @return array{0: User, 1: string, 2: string} user, secret, bearer token */
    private function twoFactorUserWithSession(): array
    {
        $user = $this->userWithRole('learner');
        [$secret] = $this->enableTwoFactor($user);

        return [$user->refresh(), $secret, $this->loginAs($user->refresh())];
    }

    // ───────────── R04-05 ─────────────

    public function test_r04_05_fifth_wrong_step_up_code_terminates_the_session(): void
    {
        [$user, , $token] = $this->twoFactorUserWithSession();

        for ($i = 1; $i < TwoFactorService::MAX_CODE_FAILURES; $i++) {
            $this->verifyCode($token, '000000')->assertUnprocessable();
        }

        $this->verifyCode($token, '000000')
            ->assertUnauthorized()
            ->assertJsonPath('code', 'mfa_attempts_exceeded');

        $session = $user->sessions()->first();
        $this->assertNotNull($session->revoked_at, 'session revoked after the 5th wrong code');
        $this->assertSame('security', $session->revoke_reason);
        $this->assertDatabaseHas('auth_events', ['user_id' => $user->id, 'event' => 'mfa_attempts_exceeded']);
        $this->assertSame(0, $user->tokens()->count(), 'bearer token deleted');

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/me/2fa')->assertUnauthorized();
    }

    public function test_r04_05_correct_code_resets_the_failure_counter(): void
    {
        [$user, $secret, $token] = $this->twoFactorUserWithSession();

        for ($i = 1; $i < TwoFactorService::MAX_CODE_FAILURES; $i++) {
            $this->verifyCode($token, '000000')->assertUnprocessable();
        }
        $this->verifyCode($token, $this->totp($secret))->assertOk();

        // a fresh series of 4 wrong codes is tolerated again
        for ($i = 1; $i < TwoFactorService::MAX_CODE_FAILURES; $i++) {
            $this->verifyCode($token, '000000')->assertUnprocessable();
        }
        $this->assertNull($user->sessions()->first()->revoked_at);
    }

    public function test_r04_05_failures_count_across_sensitive_2fa_actions(): void
    {
        [$user, , $token] = $this->twoFactorUserWithSession();

        for ($i = 1; $i < TwoFactorService::MAX_CODE_FAILURES; $i++) {
            $this->verifyCode($token, '000000')->assertUnprocessable();
        }

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson('/api/v1/me/2fa/recovery-codes', [
            'current_password' => self::PASSWORD,
            'code' => '000000',
        ])->assertUnauthorized()->assertJsonPath('code', 'mfa_attempts_exceeded');

        $this->assertNotNull($user->sessions()->first()->revoked_at);
        $this->assertTrue($user->refresh()->two_factor_confirmed_at !== null, '2FA itself stays enabled');
    }

    public function test_r04_05_counter_is_per_session(): void
    {
        [$user, $secret, $tokenA] = $this->twoFactorUserWithSession();
        $tokenB = $this->loginAs($user);

        for ($i = 1; $i < TwoFactorService::MAX_CODE_FAILURES; $i++) {
            $this->verifyCode($tokenA, '000000')->assertUnprocessable();
        }

        // another session of the same user is not affected
        $this->verifyCode($tokenB, '000000')->assertUnprocessable();
        $this->verifyCode($tokenB, $this->totp($secret))->assertOk();
        $this->assertSame(0, $user->sessions()->whereNotNull('revoked_at')->count());
    }

    public function test_r04_05_enrolment_confirmation_is_not_limited(): void
    {
        $user = $this->userWithRole('learner');
        $token = $this->loginAs($user);
        $this->withToken($token)->postJson('/api/v1/me/2fa/enable', ['current_password' => self::PASSWORD])->assertOk();

        for ($i = 1; $i <= TwoFactorService::MAX_CODE_FAILURES + 1; $i++) {
            $this->app['auth']->forgetGuards();
            $this->withToken($token)->postJson('/api/v1/me/2fa/confirm', ['code' => '000000'])->assertUnprocessable();
        }

        $this->assertNull($user->sessions()->first()->revoked_at, 'typos while enrolling never end the session');
    }

    public function test_r04_05_request_already_in_flight_gets_no_extra_guess_after_termination(): void
    {
        [$user, $secret, $token] = $this->twoFactorUserWithSession();
        $accessToken = PersonalAccessToken::findToken($token);

        for ($i = 1; $i < TwoFactorService::MAX_CODE_FAILURES; $i++) {
            $this->verifyCode($token, '000000')->assertUnprocessable();
        }
        $this->verifyCode($token, '000000')->assertUnauthorized();

        // A request admitted by the middleware before the revocation still carries the token in memory:
        // it must be refused before any code check — even with the correct code.
        $inFlight = $user->fresh()->withAccessToken($accessToken);
        try {
            app(TwoFactorService::class)->stepUp($inFlight, $this->totp($secret));
            $this->fail('in-flight request was allowed another guess');
        } catch (TwoFactorChallengeException $e) {
            $this->assertSame('mfa_attempts_exceeded', $e->errorCode);
        }

        $this->assertSame(1, AuthEvent::query()->where('user_id', $user->id)->where('event', 'mfa_attempts_exceeded')->count(),
            'termination is recorded once');
    }

    public function test_r04_05_user_wide_cap_limits_guessing_across_sessions(): void
    {
        [$user, $secret, $tokenA] = $this->twoFactorUserWithSession();
        $tokenB = $this->loginAs($user);
        $tokenC = $this->loginAs($user);
        $perSession = TwoFactorService::MAX_CODE_FAILURES - 1;

        for ($i = 0; $i < $perSession; $i++) {
            $this->verifyCode($tokenA, '000000')->assertUnprocessable();
            $this->verifyCode($tokenB, '000000')->assertUnprocessable();
        }

        // total so far = 2 × 4 = 8; the cap (10) is reached on the 2nd wrong code of session C
        $this->verifyCode($tokenC, '000000')->assertUnprocessable();
        $this->verifyCode($tokenC, '000000')
            ->assertUnauthorized()
            ->assertJsonPath('code', 'mfa_attempts_exceeded');

        $this->assertSame(1, $user->sessions()->whereNotNull('revoked_at')->count(), 'only the guessing session is ended');

        // the cap never blocks a correct code: the owner on a new session succeeds, which resets the counters
        $tokenD = $this->loginAs($user);
        $this->verifyCode($tokenD, $this->totp($secret))->assertOk();
        $this->verifyCode($tokenD, '000000')->assertUnprocessable();
    }

    // ───────────── R04-08 ─────────────

    public function test_r04_08_code_is_rejected_while_another_request_holds_the_verify_lock(): void
    {
        $user = $this->userWithRole('learner');
        [$secret] = $this->enableTwoFactor($user);
        $user->refresh();
        $service = app(TwoFactorService::class);
        $code = $this->totp($secret);
        // time is frozen in these tests, so a blocking wait would never time out: do not wait.
        config(['solaris.two_factor.verify_lock_wait_seconds' => 0]);

        $lock = Cache::lock("2fa:verify_lock:{$user->id}", 10);
        $this->assertTrue($lock->get(), 'simulated concurrent request holds the lock');

        $this->assertFalse($service->verify($user, $code), 'fails closed while the lock is held');

        $lock->release();
        $this->assertTrue($service->verify($user, $code), 'accepted once the lock is free');
        $this->assertFalse($service->verify($user, $code), 'and never twice (replay)');
    }

    public function test_r04_08_concurrent_completion_of_the_same_challenge_is_rejected(): void
    {
        $user = $this->userWithRole('learner');
        [$secret] = $this->enableTwoFactor($user);
        $challenge = $this->postJson('/api/v1/auth/login', ['identifier' => $user->email, 'password' => self::PASSWORD])
            ->assertOk()->json('challenge_token');

        $lock = Cache::lock('2fa:challenge:'.hash('sha256', $challenge).':lock', 10);
        $this->assertTrue($lock->get(), 'simulated request already completing this challenge');

        $this->postJson('/api/v1/auth/2fa/challenge', ['challenge_token' => $challenge, 'code' => $this->totp($secret)])
            ->assertStatus(409)
            ->assertJsonPath('code', 'challenge_in_progress');
        $this->assertSame(0, $user->tokens()->count(), 'no token issued for the concurrent request');

        $lock->release();
        $this->postJson('/api/v1/auth/2fa/challenge', ['challenge_token' => $challenge, 'code' => $this->totp($secret)])
            ->assertOk();
        $this->postJson('/api/v1/auth/2fa/challenge', ['challenge_token' => $challenge, 'code' => $this->totp($secret)])
            ->assertUnauthorized();
        $this->assertSame(1, $user->tokens()->count(), 'exactly one token per challenge');
    }

    public function test_r04_08_challenges_of_the_same_user_are_processed_one_at_a_time(): void
    {
        $user = $this->userWithRole('learner');
        [$secret] = $this->enableTwoFactor($user);
        $challenge = $this->postJson('/api/v1/auth/login', ['identifier' => $user->email, 'password' => self::PASSWORD])
            ->assertOk()->json('challenge_token');
        config(['solaris.two_factor.verify_lock_wait_seconds' => 0]); // frozen time: do not wait

        // another challenge of the same account is being completed right now
        $lock = Cache::lock("2fa:challenge_user:{$user->id}", 10);
        $this->assertTrue($lock->get());

        $this->postJson('/api/v1/auth/2fa/challenge', ['challenge_token' => $challenge, 'code' => '000000'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'challenge_in_progress');
        $this->assertSame(0, (int) $user->refresh()->failed_login_count, 'a refused concurrent request is not evaluated');

        $lock->release();
        $this->postJson('/api/v1/auth/2fa/challenge', ['challenge_token' => $challenge, 'code' => $this->totp($secret)])
            ->assertOk();
        $this->assertSame(1, $user->tokens()->count());
    }

    // ───────────── auth_events: lockout from the 2FA challenge ─────────────

    public function test_lockout_started_by_the_challenge_is_recorded_once(): void
    {
        $user = $this->userWithRole('learner');
        $this->enableTwoFactor($user);
        $challenge = $this->postJson('/api/v1/auth/login', ['identifier' => $user->email, 'password' => self::PASSWORD])
            ->assertOk()->json('challenge_token');

        for ($i = 1; $i <= 5; $i++) {
            $this->postJson('/api/v1/auth/2fa/challenge', ['challenge_token' => $challenge, 'code' => '000000'])
                ->assertUnauthorized();
        }

        $this->assertTrue($user->refresh()->locked_until->isFuture());
        $events = AuthEvent::query()->where('user_id', $user->id)->where('event', 'lockout')->get();
        $this->assertCount(1, $events);
        $this->assertSame('two_factor_challenge', $events->first()->metadata['source']);
    }

    // ───────────── R04-09 ─────────────

    public function test_r04_09_suite_runs_on_the_testing_database(): void
    {
        $this->assertSame(TestCase::TESTING_DATABASE, config('database.connections.'.config('database.default').'.database'));
    }

    public function test_r04_09_guard_refuses_any_other_database(): void
    {
        TestCase::assertTestingDatabase('mysql', 'solaris_testing'); // allowed: no exception

        foreach (['solaris_backend', '', null] as $database) {
            try {
                TestCase::assertTestingDatabase('mysql', $database);
                $this->fail('guard accepted database '.var_export($database, true));
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('only [solaris_testing] is allowed', $e->getMessage());
            }
        }
    }
}
