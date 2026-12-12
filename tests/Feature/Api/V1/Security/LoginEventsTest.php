<?php

namespace Tests\Feature\Api\V1\Security;

use App\Models\AuthEvent;
use App\Models\User;
use App\Services\Auth\AuthEventRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\InteractsWithRbac;
use Tests\Concerns\InteractsWithTwoFactor;
use Tests\TestCase;

/**
 * SEC-06 (استثناء معتمد) — أحداث login_failed / login_succeeded / lockout في مسار الدخول:
 *  - لا تغيير في ردود الدخول (R04-06 يبقى: رد موحّد لكل فشل قبل إثبات بيانات الاعتماد).
 *  - login_succeeded بعد اكتمال المصادقة فقط (بعد 2FA إن كان مفعّلًا).
 *  - lockout مرة واحدة عند بدء القفل، وبلا تكرار مع مسار تحدّي 2FA.
 *  - لا بريد/هاتف خام ولا كلمة مرور ولا OTP ولا توكن في auth_events — identifier_hash فقط.
 */
class LoginEventsTest extends TestCase
{
    use InteractsWithRbac, InteractsWithTwoFactor, RefreshDatabase;

    private const GENERIC = ['message' => 'بيانات الدخول غير صحيحة.'];

    private const WRONG_PASSWORD = 'Wrong-Password-123!';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
        $this->travelTo(now()->startOfMinute());
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    private function login(string $identifier, string $password): TestResponse
    {
        return $this->postJson('/api/v1/auth/login', ['identifier' => $identifier, 'password' => $password]);
    }

    private function events(string $event, ?User $user = null)
    {
        return AuthEvent::query()
            ->where('event', $event)
            ->when($user, fn ($q) => $q->where('user_id', $user->id))
            ->orderBy('id')
            ->get();
    }

    /** لا قيمة سرية أو معرّف خام في أي صف من auth_events. */
    private function assertNoSecretsStored(array $secrets): void
    {
        $dump = json_encode(AuthEvent::query()->get()->map->getAttributes()->all(), JSON_UNESCAPED_UNICODE);
        foreach ($secrets as $secret) {
            $this->assertStringNotContainsStringIgnoringCase($secret, $dump, 'قيمة خام مخزنة في auth_events');
        }
    }

    public function test_identifier_hash_is_a_normalised_keyed_hash(): void
    {
        $hash = AuthEventRecorder::hashIdentifier('User@Example.test');

        $this->assertSame(64, strlen($hash));
        $this->assertSame($hash, AuthEventRecorder::hashIdentifier('  user@example.TEST '));
        $this->assertNotSame(hash('sha256', 'user@example.test'), $hash, 'HMAC بمفتاح التطبيق، لا SHA-256 مجرد قابل للتخمين');
    }

    public function test_unknown_identifier_records_login_failed_without_user(): void
    {
        $this->login('ghost@example.test', self::WRONG_PASSWORD)->assertUnauthorized()->assertExactJson(self::GENERIC);

        $events = $this->events('login_failed');
        $this->assertCount(1, $events);
        $this->assertNull($events[0]->user_id);
        $this->assertSame(AuthEventRecorder::hashIdentifier('ghost@example.test'), $events[0]->identifier_hash);
        $this->assertSame(['reason' => 'unknown_identifier'], $events[0]->metadata);
        $this->assertNotNull($events[0]->ip_address);
        $this->assertNoSecretsStored(['ghost@example.test', self::WRONG_PASSWORD]);
    }

    public function test_wrong_password_records_login_failed_and_response_is_unchanged(): void
    {
        $user = User::factory()->create(['phone' => '+963900000001']);

        $this->login($user->email, self::WRONG_PASSWORD)->assertUnauthorized()->assertExactJson(self::GENERIC);
        $this->login($user->phone, self::WRONG_PASSWORD)->assertUnauthorized()->assertExactJson(self::GENERIC);

        $events = $this->events('login_failed', $user);
        $this->assertCount(2, $events);
        $this->assertSame(['reason' => 'invalid_password'], $events[0]->metadata);
        $this->assertSame(AuthEventRecorder::hashIdentifier($user->email), $events[0]->identifier_hash);
        $this->assertSame(AuthEventRecorder::hashIdentifier($user->phone), $events[1]->identifier_hash);
        $this->assertSame(0, $this->events('login_succeeded')->count());
        $this->assertSame(0, $this->events('lockout')->count());
        $this->assertNoSecretsStored([$user->email, $user->phone, self::WRONG_PASSWORD]);
    }

    public function test_lockout_is_recorded_exactly_once_when_the_lock_starts(): void
    {
        $user = User::factory()->create();

        for ($i = 1; $i <= 4; $i++) {
            $this->login($user->email, self::WRONG_PASSWORD)->assertUnauthorized()->assertExactJson(self::GENERIC);
        }
        $this->assertSame(0, $this->events('lockout')->count());

        $this->login($user->email, self::WRONG_PASSWORD)->assertUnauthorized()->assertExactJson(self::GENERIC);
        $this->assertTrue($user->refresh()->locked_until->isFuture(), 'القفل بعد 5 محاولات كما كان');
        $this->assertSame(5, $user->failed_login_count);

        // محاولات أثناء القفل (خاطئة وصحيحة): نفس الرد، لا lockout جديد، ولا تمديد للقفل.
        $lockedUntil = $user->locked_until->toIso8601String();
        $this->login($user->email, self::WRONG_PASSWORD)->assertUnauthorized()->assertExactJson(self::GENERIC);
        $this->login($user->email, self::PASSWORD)->assertUnauthorized()->assertExactJson(self::GENERIC);
        $this->assertSame($lockedUntil, $user->refresh()->locked_until->toIso8601String());

        $lockouts = $this->events('lockout', $user);
        $this->assertCount(1, $lockouts);
        $this->assertSame('password', $lockouts[0]->metadata['source']);
        $this->assertSame(5, $lockouts[0]->metadata['failed_login_count']);
        $this->assertSame($lockedUntil, $lockouts[0]->metadata['locked_until']);

        $reasons = $this->events('login_failed', $user)->pluck('metadata.reason')->all();
        $this->assertSame([...array_fill(0, 5, 'invalid_password'), 'account_locked', 'account_locked'], $reasons);
        $this->assertSame(0, $this->events('login_succeeded')->count());
    }

    public function test_a_new_lock_after_expiry_records_a_new_lockout(): void
    {
        $user = User::factory()->create();
        for ($i = 0; $i < 5; $i++) {
            $this->login($user->email, self::WRONG_PASSWORD);
        }
        $this->travel(16)->minutes();
        for ($i = 0; $i < 5; $i++) {
            $this->login($user->email, self::WRONG_PASSWORD);
        }

        $this->assertSame(2, $this->events('lockout', $user)->count(), 'قفلان منفصلان = حدثان');
    }

    public function test_successful_login_without_2fa_records_login_succeeded_with_session(): void
    {
        // كلمة مرور مميزة: "password" الافتراضية تطابق قيمة method المشروعة فتعطي إنذارًا كاذبًا.
        $password = 'Distinct-Secret-9471!';
        $user = User::factory()->create(['password' => Hash::make($password)]);

        $token = $this->login($user->email, $password)->assertOk()->json('access_token');

        $events = $this->events('login_succeeded', $user);
        $this->assertCount(1, $events);
        $this->assertSame(['method' => 'password'], $events[0]->metadata);
        $this->assertSame($user->sessions()->sole()->getKey(), $events[0]->session_id);
        $this->assertNull($events[0]->identifier_hash, 'الحدث مرتبط بالمستخدم والجلسة — لا حاجة لمعرّف');
        $this->assertSame(0, $this->events('login_failed')->count());
        $this->assertNoSecretsStored([$user->email, $password, $token, explode('|', $token)[1]]);
    }

    public function test_inactive_account_with_correct_password_records_login_failed_and_keeps_403(): void
    {
        $user = User::factory()->create(['status' => 'suspended']);

        $this->login($user->email, self::PASSWORD)
            ->assertForbidden()
            ->assertExactJson(['message' => 'الحساب غير مفعل أو غير متاح لتسجيل الدخول.']);

        $this->assertSame(['reason' => 'account_inactive'], $this->events('login_failed', $user)->sole()->metadata);
        $this->assertSame(0, $this->events('login_succeeded')->count());
    }

    public function test_with_2fa_login_succeeded_is_written_only_after_the_challenge(): void
    {
        $user = $this->userWithRole('learner');
        [$secret] = $this->enableTwoFactor($user);

        $challenge = $this->login($user->email, self::PASSWORD)->assertOk()->json('challenge_token');
        $this->assertSame(0, $this->events('login_succeeded')->count(), 'كلمة المرور وحدها ليست مصادقة مكتملة');

        $code = $this->totp($secret);
        $token = $this->postJson('/api/v1/auth/2fa/challenge', ['challenge_token' => $challenge, 'code' => $code])
            ->assertOk()
            ->json('access_token');

        $events = $this->events('login_succeeded', $user);
        $this->assertCount(1, $events);
        $this->assertSame($user->sessions()->sole()->getKey(), $events[0]->session_id);
        $this->assertNotSame('password', $events[0]->metadata['method']);
        $this->assertSame(1, $this->events('mfa_challenge_passed', $user)->count());
        $this->assertNoSecretsStored([$user->email, $challenge, $code, $secret, explode('|', $token)[1]]);
    }

    public function test_2fa_lockout_is_recorded_once_and_not_duplicated_by_the_login_path(): void
    {
        $user = $this->userWithRole('learner');
        $this->enableTwoFactor($user);
        $challenge = $this->login($user->email, self::PASSWORD)->assertOk()->json('challenge_token');

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/2fa/challenge', ['challenge_token' => $challenge, 'code' => '000000'])->assertUnauthorized();
        }
        $this->assertTrue($user->refresh()->locked_until->isFuture());

        // محاولات دخول إضافية أثناء القفل لا تضيف lockout.
        $this->login($user->email, self::PASSWORD)->assertUnauthorized()->assertExactJson(self::GENERIC);
        $this->login($user->email, self::WRONG_PASSWORD)->assertUnauthorized()->assertExactJson(self::GENERIC);

        $lockouts = $this->events('lockout', $user);
        $this->assertCount(1, $lockouts);
        $this->assertSame('two_factor_challenge', $lockouts[0]->metadata['source']);
        $this->assertSame(5, $this->events('mfa_challenge_failed', $user)->count());
        $this->assertSame(0, $this->events('login_succeeded')->count());
        $this->assertNoSecretsStored(['000000', $challenge]);
    }

    public function test_mixed_password_and_2fa_failures_lock_once(): void
    {
        $user = $this->userWithRole('learner');
        $this->enableTwoFactor($user);

        for ($i = 0; $i < 3; $i++) {
            $this->login($user->email, self::WRONG_PASSWORD)->assertUnauthorized();
        }
        $challenge = $this->login($user->email, self::PASSWORD)->assertOk()->json('challenge_token');
        for ($i = 0; $i < 2; $i++) {
            $this->postJson('/api/v1/auth/2fa/challenge', ['challenge_token' => $challenge, 'code' => '000000'])->assertUnauthorized();
        }

        $this->assertTrue($user->refresh()->locked_until->isFuture());
        $lockouts = $this->events('lockout', $user);
        $this->assertCount(1, $lockouts, 'القفل يبدأ مرة واحدة أيًّا كان المسار الذي أكمل العدّ');
        $this->assertSame('two_factor_challenge', $lockouts[0]->metadata['source']);
    }
}
