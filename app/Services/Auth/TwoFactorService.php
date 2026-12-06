<?php

namespace App\Services\Auth;

use App\Models\AuthEvent;
use App\Models\User;
use App\Services\Notifications\NotificationService;
use App\Services\SessionService;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

/**
 * التحقق الثنائي TOTP — K1 · NFR-SEC-002 · القرار D8.
 *
 * كل منطق 2FA هنا، ويستخدمه K2 (تحدّي الدخول و step-up) عبر verify() و useRecoveryCode().
 *
 * قواعد ملزمة:
 *  - الـ secret يُخزَّن مشفّرًا (cast encrypted في User) ولا يظهر في أي استجابة بعد التأكيد ولا في السجلات.
 *  - التحقق بنافذة ±1 خطوة (30 ثانية)، ولا يُقبل نفس الرمز مرتين: آخر timestep مستخدم يُحفظ في الـ cache.
 *  - رموز الاسترداد تُخزَّن hash (sha256) داخل الحقل المشفّر، تُقارن بـ hash_equals، وكل رمز يُستخدم مرة واحدة.
 *  - الوقت يُقرأ من now() (Carbon) حتى تُثبَّت الاختبارات دون الاعتماد على الساعة.
 *  - R04-08: فحص الرمز وتسجيل آخر timestep يتمّان تحت قفل لكل مستخدم، فلا يُقبل نفس الرمز في طلبين متزامنين.
 *  - R04-05: الرموز الخاطئة في العمليات المحمية بجلسة (step-up، إعادة توليد الرموز، التعطيل) تُعدّ لكل جلسة
 *    ولكل مستخدم (عبر كل جلساته)؛ بعد MAX_CODE_FAILURES للجلسة أو MAX_USER_CODE_FAILURES للمستخدم
 *    تُنهى الجلسة الحالية (security) ويلزم تسجيل الدخول من جديد. الفحص والعدّ يتمّان تحت قفل المستخدم.
 */
class TwoFactorService
{
    private const STEP_SECONDS = 30;

    /** R04-05: عدد الرموز الخاطئة المسموح بها لكل جلسة قبل إنهائها. */
    public const MAX_CODE_FAILURES = 5;

    /** R04-05: سقف الرموز الخاطئة لكل مستخدم عبر كل جلساته (يمنع تجاوز الحد بفتح جلسات متعددة). */
    public const MAX_USER_CODE_FAILURES = 10;

    /** R04-05: مدة الاحتفاظ بعدّاد الرموز الخاطئة (يُصفَّر عند النجاح). */
    private const CODE_FAILURE_WINDOW_MINUTES = 15;

    /** R04-08: مدة قفل التحقق لكل مستخدم (مدة الانتظار في solaris.two_factor.verify_lock_wait_seconds). */
    private const VERIFY_LOCK_SECONDS = 10;

    private const NOTIFICATION_TYPE = 'security.two_factor_changed';

    public function __construct(
        private readonly Google2FA $engine,
        private readonly SessionService $sessions,
        private readonly NotificationService $notifications,
        private readonly StepUpService $stepUp,
    ) {}

    // ───────────── الحالة ─────────────

    public function isEnabled(User $user): bool
    {
        return $user->two_factor_confirmed_at !== null;
    }

    public function isPending(User $user): bool
    {
        return $user->two_factor_secret !== null && ! $this->isEnabled($user);
    }

    public function remainingRecoveryCodes(User $user): int
    {
        return $this->isEnabled($user) ? count($user->two_factor_recovery_codes ?? []) : 0;
    }

    // ───────────── دورة الحياة (يستدعيها الـ Controller) ─────────────

    /**
     * بدء التفعيل: secret جديد غير مؤكَّد (يستبدل أي إعداد معلّق سابق).
     *
     * @return array{secret: string, otpauth_url: string, qr_svg: string}
     */
    public function start(User $user): array
    {
        if ($this->isEnabled($user)) {
            throw new ConflictHttpException('التحقق الثنائي مفعّل بالفعل. عطّله أولًا لإعادة الإعداد.');
        }

        $secret = $this->generateSecret();

        $user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();

        Cache::forget($this->lastStepKey($user));

        $url = $this->otpauthUrl($user, $secret);

        return ['secret' => $secret, 'otpauth_url' => $url, 'qr_svg' => $this->qrSvg($url)];
    }

    /**
     * تأكيد التفعيل برمز من التطبيق → two_factor_confirmed_at + رموز استرداد تُعرض مرة واحدة.
     *
     * @return list<string> رموز الاسترداد بنصّها الصريح (لا تُحفظ إلا hash)
     */
    public function confirm(User $user, string $code): array
    {
        if ($this->isEnabled($user)) {
            throw new ConflictHttpException('التحقق الثنائي مفعّل بالفعل.');
        }

        if (! $this->isPending($user)) {
            throw new ConflictHttpException('ابدأ التفعيل أولًا عبر POST /me/2fa/enable.');
        }

        $this->ensureTotp($user, $code);

        $codes = $this->generateRecoveryCodes();

        $user->forceFill([
            'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes' => array_map($this->hashRecoveryCode(...), $codes),
        ])->save();

        $this->recordEvent($user, 'mfa_enabled');
        $this->logActivity($user, 'two_factor_enabled', 'Two-factor authentication enabled');
        $this->revokeOtherSessions($user);
        $this->notify($user, 'enabled');

        return $codes;
    }

    /**
     * إعادة توليد رموز الاسترداد؛ القديمة تبطل فورًا.
     *
     * @return list<string>
     */
    public function regenerateRecoveryCodes(User $user, string $code): array
    {
        $this->ensureEnabled($user);
        $this->ensureCode($user, $code);

        $codes = $this->generateRecoveryCodes();

        $user->forceFill([
            'two_factor_recovery_codes' => array_map($this->hashRecoveryCode(...), $codes),
        ])->save();

        $this->recordEvent($user, 'mfa_recovery_codes_regenerated');
        $this->logActivity($user, 'two_factor_recovery_codes_regenerated', 'Two-factor recovery codes regenerated');

        return $codes;
    }

    /** تعطيل 2FA ومسح الحقول الثلاثة. يقبل رمز التطبيق أو رمز استرداد. */
    public function disable(User $user, string $code): void
    {
        $this->ensureEnabled($user);
        $this->ensureCode($user, $code);

        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();

        Cache::forget($this->lastStepKey($user));

        $this->recordEvent($user, 'mfa_disabled');
        $this->logActivity($user, 'two_factor_disabled', 'Two-factor authentication disabled');
        $this->revokeOtherSessions($user);
        $this->notify($user, 'disabled');
    }

    /**
     * K2 — التحقق الإضافي (step-up): رمز التطبيق أو رمز استرداد يفتح العمليات الحساسة
     * لهذه الجلسة مدة solaris.mfa.step_up_minutes (15 دقيقة).
     */
    public function stepUp(User $user, string $code): ?CarbonImmutable
    {
        $this->ensureEnabled($user);
        $this->ensureCode($user, $code);

        $until = $this->stepUp->mark($user);
        $this->recordEvent($user, 'mfa_step_up_verified');

        return $until;
    }

    /** رمز التطبيق أو رمز استرداد (دون رمي استثناء) — يستخدمه تحدّي الدخول. يعيد 'totp' | 'recovery' | null. */
    public function checkCode(User $user, ?string $code, ?string $recoveryCode): ?string
    {
        if ($code !== null && $code !== '' && $this->verify($user, $code)) {
            return 'totp';
        }

        if ($recoveryCode !== null && $recoveryCode !== '' && $this->useRecoveryCode($user, $recoveryCode)) {
            return 'recovery';
        }

        return null;
    }

    // ───────────── الأدوات الأساسية (يستخدمها K2 أيضًا) ─────────────

    public function generateSecret(): string
    {
        return $this->engine->generateSecretKey(32);
    }

    /**
     * يتحقق من رمز TOTP بنافذة ±window ويمنع إعادة استخدام نفس الرمز
     * (أي timestep ≤ آخر timestep مقبول يُرفض).
     *
     * R04-08: القراءة والمقارنة والكتابة تتم تحت قفل لكل مستخدم (Cache::lock)، فطلبان متزامنان
     * بنفس الرمز لا يُقبلان معًا. تعذّر الحصول على القفل = رفض (fail closed).
     */
    public function verify(User $user, string $code): bool
    {
        return $this->underUserLock($user, fn () => $this->verifyLocked($user, $code)) ?? false;
    }

    /** @return list<string> رموز استرداد بصيغة xxxxx-xxxxx (hex) */
    public function generateRecoveryCodes(): array
    {
        $count = (int) config('solaris.two_factor.recovery_codes', 8);

        return array_map(function () {
            $raw = bin2hex(random_bytes(5));

            return substr($raw, 0, 5).'-'.substr($raw, 5);
        }, range(1, $count));
    }

    /** يستهلك رمز استرداد صالحًا (مرة واحدة). القفل يمنع استخدام نفس الرمز في طلبين متزامنين. */
    public function useRecoveryCode(User $user, string $code): bool
    {
        if (! $this->isEnabled($user) || trim($code) === '') {
            return false;
        }

        $hash = $this->hashRecoveryCode($code);

        $remaining = DB::transaction(function () use ($user, $hash) {
            $fresh = User::query()->whereKey($user->getKey())->lockForUpdate()->first();
            $codes = $fresh?->two_factor_recovery_codes ?? [];

            foreach ($codes as $index => $stored) {
                if (hash_equals((string) $stored, $hash)) {
                    unset($codes[$index]);
                    $codes = array_values($codes);
                    $fresh->forceFill(['two_factor_recovery_codes' => $codes])->save();

                    return $codes;
                }
            }

            return null;
        });

        if ($remaining === null) {
            return false;
        }

        $user->forceFill(['two_factor_recovery_codes' => $remaining])->syncOriginal();
        $this->recordEvent($user, 'mfa_recovery_code_used', ['remaining' => count($remaining)]);

        return true;
    }

    public function currentTimestep(): int
    {
        return intdiv(now()->getTimestamp(), self::STEP_SECONDS);
    }

    public function otpauthUrl(User $user, string $secret): string
    {
        return $this->engine->getQRCodeUrl(
            (string) config('solaris.two_factor.issuer'),
            (string) ($user->email ?? $user->phone ?? $user->uuid),
            $secret,
        );
    }

    public function qrSvg(string $otpauthUrl): string
    {
        $svg = (new Writer(new ImageRenderer(new RendererStyle(192, 1), new SvgImageBackEnd)))
            ->writeString($otpauthUrl);

        // إزالة تصريح XML ليُضمَّن الـ SVG مباشرة في الواجهة.
        return trim(preg_replace('/^<\?xml[^>]*\?>\s*/', '', $svg));
    }

    // ───────────── داخلي ─────────────

    private function ensureEnabled(User $user): void
    {
        if (! $this->isEnabled($user)) {
            throw new ConflictHttpException('التحقق الثنائي غير مفعّل.');
        }
    }

    /** رمز التطبيق فقط (التأكيد). */
    private function ensureTotp(User $user, string $code): void
    {
        if (! $this->verify($user, $code)) {
            $this->failed($user);
        }
    }

    /**
     * رمز التطبيق أو رمز استرداد (step-up، التعطيل وإعادة التوليد — مفيد عند فقدان الجهاز).
     * R04-05: الفشل يُعدّ لكل جلسة، والنجاح يصفّر العدّاد.
     */
    private function ensureCode(User $user, string $code): void
    {
        // فحص الحد + التحقق + العدّ في قسم حرج واحد: الطلبات المتزامنة على نفس الجلسة لا تحصل على تخمينات إضافية.
        $outcome = $this->underUserLock($user, function () use ($user, $code): string {
            if ($this->codeFailuresBlocked($user)) {
                return 'blocked';
            }

            if ($this->verifyLocked($user, $code) || $this->useRecoveryCode($user, $code)) {
                $this->resetCodeFailures($user);

                return 'ok';
            }

            return $this->registerCodeFailure($user) ? 'limit_reached' : 'invalid';
        });

        match ($outcome) {
            'ok' => null,
            'blocked' => $this->attemptsExceeded($user),
            'limit_reached' => $this->attemptsExceeded($user, wrongCode: true),
            default => $this->failed($user), // 'invalid' أو تعذّر القفل (null) — رفض دون قبول الرمز
        };
    }

    /** رمز خاطئ (422). التأكيد عند التفعيل لا يُعدّ: الـ secret اختاره صاحب الحساب للتو ولا يحمي شيئًا بعد. */
    private function failed(User $user): never
    {
        $this->recordEvent($user, 'mfa_failed');

        throw ValidationException::withMessages([
            'code' => 'رمز التحقق غير صحيح أو مستخدم مسبقًا.',
        ]);
    }

    /** R04-05: تجاوز الحد → إنهاء الجلسة الحالية و 401 mfa_attempts_exceeded. */
    private function attemptsExceeded(User $user, bool $wrongCode = false): never
    {
        if ($wrongCode) {
            $this->recordEvent($user, 'mfa_failed');
        }

        $this->terminateCurrentSession($user);

        throw new TwoFactorChallengeException(
            401,
            'mfa_attempts_exceeded',
            'تجاوزت عدد محاولات رمز التحقق المسموح بها. أُنهيت الجلسة — سجّل الدخول من جديد.',
        );
    }

    /**
     * R04-08: ينفّذ $callback تحت قفل المستخدم (Cache::lock). يعيد null إن تعذّر القفل خلال مدة الانتظار
     * (fail closed). القفل غير قابل لإعادة الدخول: لا تستدعِ verify() من داخل $callback — استخدم verifyLocked().
     */
    private function underUserLock(User $user, Closure $callback): mixed
    {
        try {
            return Cache::lock($this->verifyLockKey($user), self::VERIFY_LOCK_SECONDS)
                ->block((int) config('solaris.two_factor.verify_lock_wait_seconds', 5), $callback);
        } catch (LockTimeoutException) {
            return null;
        }
    }

    /** التحقق من رمز TOTP — يُستدعى تحت قفل المستخدم فقط. */
    private function verifyLocked(User $user, string $code): bool
    {
        $secret = $user->two_factor_secret;
        $code = trim($code);

        if (! $secret || ! preg_match('/^\d{6}$/', $code)) {
            return false;
        }

        return $this->matchAndConsume($user, $secret, $code);
    }

    /** R04-08: المقارنة وتسجيل آخر timestep — تُستدعى تحت قفل المستخدم فقط. */
    private function matchAndConsume(User $user, string $secret, string $code): bool
    {
        $current = $this->currentTimestep();
        $window = (int) config('solaris.two_factor.window', 1);
        $lastUsed = Cache::get($this->lastStepKey($user));

        for ($step = $current - $window; $step <= $current + $window; $step++) {
            if ($lastUsed !== null && $step <= (int) $lastUsed) {
                continue;
            }

            if (hash_equals($this->engine->oathTotp($secret, $step), $code)) {
                // يكفي الاحتفاظ به طوال مدة صلاحية النافذة.
                Cache::put($this->lastStepKey($user), $step, now()->addSeconds(self::STEP_SECONDS * (2 * $window + 2)));

                return true;
            }
        }

        return false;
    }

    /** R04-05: الجلسة الحالية استنفدت حدها (يُفحص قبل أي تحقق؛ تحت قفل المستخدم). */
    private function codeFailuresBlocked(User $user): bool
    {
        return (int) Cache::get($this->codeFailuresKey($user), 0) >= self::MAX_CODE_FAILURES;
    }

    /** R04-05: يسجّل رمزًا خاطئًا للجلسة وللمستخدم، ويعيد true إن بلغ أحدهما حده. */
    private function registerCodeFailure(User $user): bool
    {
        $session = $this->incrementCounter($this->codeFailuresKey($user));
        $total = $this->incrementCounter($this->userCodeFailuresKey($user));

        return $session >= self::MAX_CODE_FAILURES || $total >= self::MAX_USER_CODE_FAILURES;
    }

    private function resetCodeFailures(User $user): void
    {
        Cache::forget($this->codeFailuresKey($user));
        Cache::forget($this->userCodeFailuresKey($user));
    }

    private function incrementCounter(string $key): int
    {
        Cache::add($key, 0, now()->addMinutes(self::CODE_FAILURE_WINDOW_MINUTES));

        return (int) Cache::increment($key);
    }

    /** R04-05: ينهي الجلسة الحالية (أو التوكن القديم بلا جلسة) بعد تجاوز حد المحاولات، ويسجّل ذلك. */
    private function terminateCurrentSession(User $user): void
    {
        // طلب متزامن وصل بعد إنهاء الجلسة (التوكن حُذف): لا تكرار للحدث ولا للإلغاء.
        // العدّاد لا يُصفَّر هنا عمدًا: يبقى حتى انتهاء نافذته فيُرفض أي طلب متأخر على نفس التوكن.
        $token = $user->currentAccessToken();
        if ($token instanceof PersonalAccessToken && ! PersonalAccessToken::query()->whereKey($token->getKey())->exists()) {
            return;
        }

        $session = $this->sessions->current($user);

        $this->recordEvent($user, 'mfa_attempts_exceeded', [
            'max_attempts' => self::MAX_CODE_FAILURES,
            'max_user_attempts' => self::MAX_USER_CODE_FAILURES,
        ]);
        $this->logActivity($user, 'two_factor_attempts_exceeded', 'Session terminated after repeated invalid two-factor codes');

        if ($session) {
            $this->stepUp->forget($user);
            $this->sessions->revoke($session, $user, 'security');
        } elseif (($token = $user->currentAccessToken()) instanceof PersonalAccessToken) {
            $token->delete(); // توكن قديم بلا سجل جلسة (TransientToken لا يُحذف)
        }
    }

    /**
     * عدّاد الجلسة مربوط بمعرّف التوكن (جلسة واحدة لكل توكن) لا بسجل الجلسة: عند الإلغاء يصبح
     * user_sessions.personal_access_token_id = null (nullOnDelete)، والطلبات المتزامنة تبقى تحمل نفس التوكن.
     */
    private function codeFailuresKey(User $user): string
    {
        $token = $user->currentAccessToken();

        return $token instanceof PersonalAccessToken
            ? "2fa:code_failures:token:{$token->getKey()}"
            : "2fa:code_failures:no_token:{$user->getKey()}";
    }

    private function userCodeFailuresKey(User $user): string
    {
        return "2fa:code_failures:user:{$user->getKey()}";
    }

    private function verifyLockKey(User $user): string
    {
        return "2fa:verify_lock:{$user->getKey()}";
    }

    private function hashRecoveryCode(string $code): string
    {
        return hash('sha256', strtolower(str_replace(['-', ' '], '', trim($code))));
    }

    private function lastStepKey(User $user): string
    {
        return "2fa:last_step:{$user->getKey()}";
    }

    /** إنهاء باقي الجلسات عدا الحالية (السبب security). */
    private function revokeOtherSessions(User $user): void
    {
        $this->sessions->revokeAllExcept($user, $this->sessions->current($user), $user, 'security');
    }

    /** سجل auth_events (بدون أي secret أو رمز). $sessionId يُمرَّر عند إنشاء جلسة جديدة (تحدّي الدخول). */
    public function recordEvent(User $user, string $event, array $metadata = [], int|string|null $sessionId = null): void
    {
        $request = request();

        AuthEvent::query()->create([
            'user_id' => $user->getKey(),
            'session_id' => $sessionId ?? $this->sessions->current($user)?->getKey(),
            'event' => $event,
            'ip_address' => $request?->ip(),
            'user_agent' => $request?->userAgent(),
            'metadata' => $metadata ?: null,
        ]);
    }

    private function logActivity(User $user, string $event, string $description): void
    {
        $request = request();
        $sessionId = $this->sessions->current($user)?->getKey();

        activity('security')
            ->causedBy($user)
            ->performedOn($user)
            ->tap(function ($activity) use ($request, $sessionId) {
                $activity->sensitivity = 'sensitive';
                $activity->ip_address = $request?->ip();
                $activity->user_agent = $request?->userAgent();
                $activity->session_id = $sessionId;
            })
            ->event($event)
            ->log($description);
    }

    /** إشعار أمني — فشله يُسجَّل ولا يُفشل العملية (النوع يضيفه N5). */
    private function notify(User $user, string $action): void
    {
        try {
            $this->notifications->send($user, self::NOTIFICATION_TYPE, ['action' => $action]);
        } catch (Throwable $e) {
            Log::warning('Two-factor notification was not sent', [
                'user_id' => $user->getKey(),
                'type' => self::NOTIFICATION_TYPE,
                'error' => $e::class,
            ]);
        }
    }
}
