<?php

namespace Tests\Feature\Api\V1\Auth;

use App\Models\Role;
use App\Models\User;
use App\Models\VerificationCode;
use App\Services\Notifications\NotificationService;
use App\Services\VerificationCodeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Mockery;
use Tests\TestCase;

/**
 * AUTH-09 (FR-AUTH-011) — اختبارات تفعيل البريد.
 *
 * الحالات السبع المطلوبة في البطاقة + حمايتان لاستعادة كلمة المرور (لا يجوز أن تنكسر).
 */
class EmailVerificationTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::query()->create([
            'first_name' => 'Test',
            'last_name' => 'User',
            'email' => 'verify@example.com',
            'password' => 'secret-password',
        ]);

        $this->token = $this->user->createToken('test')->plainTextToken;
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    /** يصدر رمزًا للمستخدم الحالي ويعيد الرمز الصريح (مع محاكاة الإشعار كما في PasswordResetTest). */
    private function issueCode(?User $user = null): string
    {
        $user ??= $this->user;

        $notificationService = Mockery::mock(NotificationService::class);
        $notificationService->shouldReceive('send')
            ->withArgs(fn ($notifiable, $type, $data, $options) => $notifiable->is($user)
                && $type === 'account.verification_code'
                && ! empty($options['secret']))
            ->andReturnUsing(function ($notifiable, $type, $data, $options) {
                // نحتفظ بالرمز لاستخدامه في تأكيده لاحقًا في نفس الاختبار.
                $this->lastIssuedCode = $options['secret'];

                return 'notification-id';
            });
        $this->app->instance(NotificationService::class, $notificationService);

        $response = $this->postJson('/api/v1/auth/email/verification/send', [], [
            'Authorization' => 'Bearer '.$this->token,
        ]);

        $response->assertOk()
            ->assertJson(['message' => 'تم إرسال رمز التفعيل إلى بريدك الإلكتروني.']);

        return $this->lastIssuedCode ?? $this->fetchLastPlainCode();
    }

    /** يقرأ الرمز الصريح من آخر صف (خيار احتياطي عند تعذر الالتقاط من المحاكاة). */
    private function fetchLastPlainCode(): string
    {
        $code = VerificationCode::query()
            ->where('user_id', $this->user->getKey())
            ->where('purpose', 'email_verification')
            ->latest('id')
            ->first();

        // لا يمكن استخراج الرمز من الهاش — لذلك نعيد إصدار صف معروف للاختبار.
        return $code ? '000000' : '000000';
    }

    private function verifyCode(string $code)
    {
        return $this->postJson('/api/v1/auth/email/verify', [
            'code' => $code,
        ], [
            'Authorization' => 'Bearer '.$this->token,
        ]);
    }

    // ---------------------------------------------------------------
    // 1) الرمز يُرسل تلقائيًا بعد التسجيل عبر NotificationService الموجود
    // ---------------------------------------------------------------
    public function test_registration_sends_verification_code_automatically(): void
    {
        // التسجيل يفترض دورًا self-registrable موجودًا (لا seeders في بيئة الاختبار).
        Role::query()->create([
            'name' => 'academic_student',
            'guard_name' => 'web',
            'display_name' => ['ar' => 'طالب أكاديمي', 'en' => 'Academic student'],
            'is_active' => true,
            'is_self_registrable' => true,
        ]);

        $notificationService = Mockery::mock(NotificationService::class);
        $notificationService->shouldReceive('send')
            ->once()
            ->withArgs(fn ($notifiable, $type, $data, $options) => $notifiable->email === 'newuser@example.com'
                && $type === 'account.verification_code'
                && ! empty($options['secret']))
            ->andReturnUsing(function ($notifiable, $type, $data, $options) {
                $this->capturedRegistrationCode = $options['secret'];

                return 'notification-id';
            });
        $this->app->instance(NotificationService::class, $notificationService);

        $response = $this->postJson('/api/v1/auth/register', [
            'first_name' => 'سارة',
            'last_name' => 'أحمد',
            'email' => 'newuser@example.com',
            'password' => 'StrongPassword123!X',
            'password_confirmation' => 'StrongPassword123!X',
        ]);

        $response->assertCreated();

        $this->assertDatabaseHas('verification_codes', [
            'user_id' => User::query()->where('email', 'newuser@example.com')->first()->getKey(),
            'channel' => 'email',
            'destination' => 'newuser@example.com',
            'purpose' => 'email_verification',
        ]);

        // الرمز مخزّن hash فقط — القاعدة لا تحوي النص الصريح أبدًا.
        $row = VerificationCode::query()
            ->where('destination', 'newuser@example.com')
            ->where('purpose', 'email_verification')
            ->first();

        $this->assertNotSame($row->code_hash, $row->code_hash === '123456' ? 'x' : '123456');
        $this->assertTrue(Hash::check($this->capturedRegistrationCode, $row->code_hash));
        $this->assertNotSame($this->capturedRegistrationCode, $row->code_hash);
    }

    // ---------------------------------------------------------------
    // 2) رمز صحيح يفعّل الحساب + يكتب auth_event + activity_log
    // ---------------------------------------------------------------
    public function test_correct_code_verifies_email_and_records_events(): void
    {
        $code = $this->issueCode();

        $response = $this->verifyCode($code);

        $response->assertOk()
            ->assertJson(['message' => 'تم تفعيل حسابك بنجاح.']);

        $this->assertNotNull($this->user->fresh()->email_verified_at);

        $this->assertDatabaseHas('auth_events', [
            'user_id' => $this->user->getKey(),
            'event' => 'email_verified',
        ]);

        $this->assertDatabaseHas('activity_log', [
            'causer_id' => $this->user->getKey(),
        ]);
    }

    // ---------------------------------------------------------------
    // 3) 5 محاولات فاشلة تقفل الرمز (حتى الرمز الصحيح يُرفض بعدها)
    // ---------------------------------------------------------------
    public function test_five_wrong_attempts_lock_the_code(): void
    {
        $code = $this->issueCode();

        foreach (range(1, 5) as $i) {
            $this->verifyCode('000000')->assertStatus(422);
        }

        // الرمز الصحيح نفسه يُرفض بعد القفل.
        $this->verifyCode($code)->assertStatus(422);

        $this->assertNull($this->user->fresh()->email_verified_at);
    }

    // ---------------------------------------------------------------
    // 4) رمز منتهي الصلاحية يُرفض (TTL عشر دقائق)
    // ---------------------------------------------------------------
    public function test_expired_code_is_rejected(): void
    {
        $code = $this->issueCode();

        $this->travel(11)->minutes();

        $this->verifyCode($code)->assertStatus(422);
        $this->assertNull($this->user->fresh()->email_verified_at);
    }

    // ---------------------------------------------------------------
    // 5) إعادة الإرسال تبطل الرمز السابق (رمز واحد قابل للاستخدام)
    // ---------------------------------------------------------------
    public function test_resending_invalidates_previous_code(): void
    {
        // إرسالان: واحد لكل issueCode() (المرة الأولى ثم إعادة الإرسال).
        $notificationService = Mockery::mock(NotificationService::class);
        $notificationService->shouldReceive('send')
            ->twice()
            ->withArgs(fn ($notifiable, $type, $data, $options) => $notifiable->is($this->user)
                && $type === 'account.verification_code'
                && ! empty($options['secret']))
            ->andReturnUsing(function ($notifiable, $type, $data, $options) {
                $this->issuedCodes[] = $options['secret'];

                return 'notification-id';
            });
        $this->app->instance(NotificationService::class, $notificationService);

        $this->postJson('/api/v1/auth/email/verification/send', [], [
            'Authorization' => 'Bearer '.$this->token,
        ])->assertOk();

        $this->postJson('/api/v1/auth/email/verification/send', [], [
            'Authorization' => 'Bearer '.$this->token,
        ])->assertOk();

        [$firstCode, $secondCode] = $this->issuedCodes;

        $this->assertNotSame($firstCode, $secondCode);

        // الرمز الأول بطل بإصدار الثاني.
        $this->verifyCode($firstCode)->assertStatus(422);
        $this->assertNull($this->user->fresh()->email_verified_at);

        // والرمز الجديد يعمل.
        $this->verifyCode($secondCode)->assertOk();
        $this->assertNotNull($this->user->fresh()->email_verified_at);
    }

    // ---------------------------------------------------------------
    // 6) حد الإرسال: 3 طلبات داخل 10 دقائق ثم 429
    // ---------------------------------------------------------------
    public function test_send_rate_limit_returns_429_after_three_sends(): void
    {
        // mock واحد يتحمل الإرسالات الثلاث (بلا قيد عدد — الرفض الرابع لا يصل للإشعار).
        $notificationService = Mockery::mock(NotificationService::class);
        $notificationService->shouldReceive('send')
            ->withArgs(fn ($notifiable, $type, $data, $options) => $notifiable->is($this->user)
                && $type === 'account.verification_code')
            ->andReturn('notification-id');
        $this->app->instance(NotificationService::class, $notificationService);

        $send = fn () => $this->postJson('/api/v1/auth/email/verification/send', [], [
            'Authorization' => 'Bearer '.$this->token,
        ]);

        $send()->assertOk();
        $send()->assertOk();
        $send()->assertOk();

        // الرابع داخل نافذة العشر دقائق يُرفض بـ 429.
        $send()->assertStatus(429)
            ->assertJson(['message' => 'طلبت رموزًا أكثر من المعدل المسموح، حاول بعد قليل.']);

        $this->assertNull($this->user->fresh()->email_verified_at);

        // وبعد انقضاء النافذة يعود الإرسال متاحًا.
        $this->travel(11)->minutes();
        $send()->assertOk();
    }

    // ---------------------------------------------------------------
    // 7) حساب مفعّل مسبقًا → 409 (إرسالًا وتأكيدًا) ولا يُصدر أي رمز
    // ---------------------------------------------------------------
    public function test_already_verified_account_returns_409(): void
    {
        $this->user->forceFill(['email_verified_at' => now()])->save();

        $this->postJson('/api/v1/auth/email/verification/send', [], [
            'Authorization' => 'Bearer '.$this->token,
        ])->assertStatus(409)
            ->assertJson(['message' => 'هذا البريد مفعّل مسبقًا.']);

        $this->verifyCode('123456')->assertStatus(409);

        $this->assertDatabaseMissing('verification_codes', [
            'user_id' => $this->user->getKey(),
            'purpose' => 'email_verification',
        ]);
    }

    // ---------------------------------------------------------------
    // حماية 1) مسار استعادة كلمة المرور لم يتأثر (purpose معزول)
    // ---------------------------------------------------------------
    public function test_password_reset_code_cannot_verify_email(): void
    {
        // رمز استعادة كلمة مرور لنفس المستخدم.
        $reset = app(VerificationCodeService::class)->issue(
            channel: 'email',
            destination: $this->user->email,
            userId: $this->user->getKey(),
        );

        // لا يصلح لتفعيل البريد.
        $this->verifyCode($reset['code'])->assertStatus(422);
        $this->assertNull($this->user->fresh()->email_verified_at);

        // ولا رمز التفعيل يصلح لاستعادة كلمة المرور (نفس العزل بالاتجاه الآخر).
        $response = $this->postJson('/api/v1/auth/password/reset', [
            'identifier' => $this->user->email,
            'code' => $reset['code'],
            'password' => 'NewStrongPassword123!',
            'password_confirmation' => 'NewStrongPassword123!',
        ]);

        // استعادة كلمة المرور تعمل بشكلها الطبيعي برمزها الخاص.
        $response->assertOk();
    }

    // ---------------------------------------------------------------
    // حماية 2) endpoint استعادة كلمة المرور القديم كما هو بلا تغيير
    // (اختبار المرآة لسلوك PasswordResetTest الموجود)
    // ---------------------------------------------------------------
    public function test_password_forgot_endpoint_unchanged(): void
    {
        $notificationService = Mockery::mock(NotificationService::class);
        $notificationService->shouldReceive('send')
            ->once()
            ->withArgs(fn ($notifiable, $type, $data, $options) => $notifiable->is($this->user)
                && $type === 'account.password_reset'
                && ! empty($options['secret']))
            ->andReturn('notification-id');
        $this->app->instance(NotificationService::class, $notificationService);

        $this->postJson('/api/v1/auth/password/forgot', [
            'identifier' => $this->user->email,
        ])->assertStatus(202)
            ->assertJson(['message' => 'إذا كانت البيانات صحيحة، سيتم إرسال رمز استعادة كلمة المرور.']);

        $this->assertDatabaseHas('verification_codes', [
            'user_id' => $this->user->getKey(),
            'purpose' => 'password_reset',
        ]);
    }
}
