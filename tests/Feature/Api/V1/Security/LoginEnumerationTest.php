<?php

namespace Tests\Feature\Api\V1\Security;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\InteractsWithRbac;
use Tests\Concerns\InteractsWithTwoFactor;
use Tests\TestCase;

/**
 * R04-06 — POST /auth/login must not reveal whether an account exists, is locked or is not active
 * before the credentials are proven. Lockout, 2FA and the route throttle keep working.
 * (The weakness pre-dates K1/K2; fixed by Mohammad Khaddour during the round-04 security review.)
 */
class LoginEnumerationTest extends TestCase
{
    use InteractsWithRbac, InteractsWithTwoFactor, RefreshDatabase;

    private const GENERIC = ['message' => 'بيانات الدخول غير صحيحة.'];

    private const WRONG_PASSWORD = 'Wrong-Password-123!';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
        $this->withoutMiddleware(ThrottleRequests::class); // the throttle has its own test below
    }

    private function login(string $identifier, string $password): TestResponse
    {
        return $this->postJson('/api/v1/auth/login', ['identifier' => $identifier, 'password' => $password]);
    }

    private function lockedUser(): User
    {
        $user = $this->userWithRole('learner');
        $user->forceFill(['failed_login_count' => 5, 'locked_until' => now()->addMinutes(10)])->save();

        return $user->refresh();
    }

    public function test_wrong_credentials_get_one_identical_answer_whatever_the_account_state(): void
    {
        $active = $this->userWithRole('learner');
        $locked = $this->lockedUser();
        $suspended = $this->userWithRole('learner');
        $suspended->forceFill(['status' => 'suspended'])->save();
        $pending = $this->userWithRole('learner');
        $pending->forceFill(['status' => 'pending_verification'])->save();
        $blocked = $this->userWithRole('learner');
        $blocked->forceFill(['status' => 'blocked'])->save();

        foreach ([
            'unknown account' => 'nobody@example.test',
            'active, wrong password' => $active->email,
            'locked, wrong password' => $locked->email,
            'suspended, wrong password' => $suspended->email,
            'pending verification, wrong password' => $pending->email,
            'blocked, wrong password' => $blocked->email,
        ] as $case => $identifier) {
            $this->login($identifier, self::WRONG_PASSWORD)
                ->assertStatus(401)
                ->assertExactJson(self::GENERIC);
        }

        $this->assertSame(0, User::query()->whereHas('tokens')->count(), 'no token issued');
    }

    public function test_locked_account_with_correct_password_gets_the_generic_answer_and_nothing_else(): void
    {
        $user = $this->lockedUser();
        $lockedUntil = $user->locked_until->toIso8601String();

        $this->login($user->email, self::PASSWORD)
            ->assertStatus(401)
            ->assertExactJson(self::GENERIC);

        $user->refresh();
        $this->assertSame(0, $user->tokens()->count(), 'no token for a locked account');
        $this->assertSame(0, $user->sessions()->count(), 'no session for a locked account');
        $this->assertSame(5, (int) $user->failed_login_count, 'attempts during the lock are not counted');
        $this->assertSame($lockedUntil, $user->locked_until->toIso8601String(), 'the lock is not extended');
    }

    public function test_locked_two_factor_account_gets_no_challenge(): void
    {
        $user = $this->userWithRole('learner');
        $this->enableTwoFactor($user);
        $user->refresh()->forceFill(['failed_login_count' => 5, 'locked_until' => now()->addMinutes(10)])->save();

        $this->login($user->email, self::PASSWORD)
            ->assertStatus(401)
            ->assertExactJson(self::GENERIC)
            ->assertJsonMissingPath('challenge_token');
    }

    public function test_inactive_status_is_disclosed_only_after_correct_credentials_and_issues_no_token(): void
    {
        $user = $this->userWithRole('learner');
        $user->forceFill(['status' => 'suspended'])->save();

        $this->login($user->email, self::WRONG_PASSWORD)->assertStatus(401)->assertExactJson(self::GENERIC);
        $this->login($user->email, self::PASSWORD)->assertForbidden();

        $this->assertSame(0, $user->tokens()->count());
        $this->assertSame(0, $user->sessions()->count());
    }

    public function test_lockout_still_starts_after_five_failures_and_expires(): void
    {
        $user = $this->userWithRole('learner');

        for ($i = 1; $i <= 5; $i++) {
            $this->login($user->email, self::WRONG_PASSWORD)->assertStatus(401)->assertExactJson(self::GENERIC);
        }
        $this->assertTrue($user->refresh()->locked_until->isFuture(), 'locked after 5 failures');

        $this->login($user->email, self::PASSWORD)->assertStatus(401)->assertExactJson(self::GENERIC);

        $this->travel(16)->minutes();
        $this->login($user->email, self::PASSWORD)->assertOk()->assertJsonStructure(['access_token']);
        $this->assertSame(0, (int) $user->refresh()->failed_login_count);
    }

    public function test_two_factor_login_still_issues_a_challenge_after_correct_credentials(): void
    {
        $user = $this->userWithRole('learner');
        $this->enableTwoFactor($user);

        $this->login($user->email, self::PASSWORD)
            ->assertOk()
            ->assertJsonPath('two_factor_required', true)
            ->assertJsonMissingPath('access_token');
    }

    public function test_password_is_hashed_once_even_when_the_account_does_not_exist(): void
    {
        // equal work for unknown and existing accounts (timing): exactly one Hash::check per attempt
        $dummy = Hash::make('placeholder');
        $hash = Hash::partialMock();
        $hash->shouldReceive('make')->andReturn($dummy);
        $hash->shouldReceive('check')->once()->andReturnFalse();

        $this->login('nobody@example.test', self::WRONG_PASSWORD)->assertStatus(401)->assertExactJson(self::GENERIC);
    }

    public function test_password_is_hashed_once_for_a_locked_account(): void
    {
        $user = $this->lockedUser();
        Hash::partialMock()->shouldReceive('check')->once()->andReturnTrue();

        $this->login($user->email, self::PASSWORD)->assertStatus(401)->assertExactJson(self::GENERIC);
    }

    public function test_route_throttle_still_applies_to_unknown_accounts(): void
    {
        $this->withMiddleware(ThrottleRequests::class);

        for ($i = 0; $i < 5; $i++) {
            $this->login('nobody@example.test', self::WRONG_PASSWORD)->assertStatus(401);
        }
        $this->login('nobody@example.test', self::WRONG_PASSWORD)->assertStatus(429);
    }
}
