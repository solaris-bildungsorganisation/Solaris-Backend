<?php

namespace App\Services\Admin;

use App\Models\AccessScope;
use App\Models\AuthEvent;
use App\Models\User;
use App\Policies\AuthEventPolicy;
use App\Policies\ScopeGuard;
use App\Services\Auth\AuthEventRecorder;
use App\Services\Rbac\AccessResolver;
use App\Services\SessionService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * SEC-06 — مراقبة الأمان وفك القفل (FR-AUTH-024, 026 · NFR-SEC).
 *
 *  - كل القراءات مفلترة بنطاق المسؤول: أحداث المستخدمين داخل نطاق auth_events.view (ScopeGuard::visibleTo)،
 *    والأحداث بلا مستخدم (معرّف غير موجود) تظهر للنطاق العام فقط.
 *  - الملخص مخزّن في الـ cache لمدة 60 ثانية، ومفتاحه يتضمن نطاقات المسؤول (لا يرى مسؤول أرقام غيره).
 *  - فك القفل: تصفير locked_until و failed_login_count تحت قفل صف، حدث unlocked في auth_events،
 *    والعملية مع السبب في activity_log.
 */
class SecurityMonitoringService
{
    /** محاولات الدخول الفاشلة (كلمة مرور أو رمز تحدّي 2FA). */
    public const FAILED_ATTEMPT_EVENTS = [AuthEventRecorder::LOGIN_FAILED, 'mfa_challenge_failed'];

    /** الأحداث المسموح بها في فلتر event. */
    public const KNOWN_EVENTS = [
        AuthEventRecorder::LOGIN_SUCCEEDED, AuthEventRecorder::LOGIN_FAILED, AuthEventRecorder::LOCKOUT,
        AuthEventRecorder::UNLOCKED,
        'password_reset_requested', 'password_reset_completed', 'password_changed',
        'mfa_enabled', 'mfa_disabled', 'mfa_failed', 'mfa_step_up_verified', 'mfa_recovery_code_used',
        'mfa_recovery_codes_regenerated', 'mfa_challenge_passed', 'mfa_challenge_failed', 'mfa_attempts_exceeded',
    ];

    public const SUMMARY_CACHE_SECONDS = 60;

    public const SUMMARY_WINDOW_HOURS = 24;

    public const TOP_IP_LIMIT = 10;

    public function __construct(
        private readonly AccessResolver $resolver,
        private readonly AuthEventRecorder $recorder,
        private readonly SessionService $sessions,
    ) {}

    /** @param  array{event?: string, user?: string, ip?: string, from?: string, to?: string, per_page?: int}  $filters */
    public function events(User $actor, array $filters): LengthAwarePaginator
    {
        $query = $this->scopedEvents($actor)
            ->with(['user' => fn ($q) => $q->withTrashed()]);

        if (isset($filters['event'])) {
            $query->where('event', $filters['event']);
        }
        if (isset($filters['user'])) {
            $query->whereHas('user', fn (Builder $u) => $u->withTrashed()->where('uuid', $filters['user']));
        }
        if (isset($filters['ip'])) {
            $query->where('ip_address', $filters['ip']);
        }
        if (isset($filters['from'])) {
            $query->where('created_at', '>=', $filters['from']);
        }
        if (isset($filters['to'])) {
            $query->where('created_at', '<=', $filters['to']);
        }

        return $query->orderByDesc('created_at')->orderByDesc('id')
            ->paginate($filters['per_page'] ?? 25)
            ->withQueryString();
    }

    /**
     * ملخص آخر 24 ساعة: محاولات فاشلة، حالات قفل، الحسابات المقفلة الآن، وأكثر 10 عناوين IP فشلًا.
     *
     * @return array{window_hours: int, cards: list<array{key: string, value: int}>, top_failed_ips: list<array{ip_address: string, failures: int}>, generated_at: string}
     */
    public function summary(User $actor): array
    {
        return Cache::remember($this->summaryCacheKey($actor), self::SUMMARY_CACHE_SECONDS, function () use ($actor) {
            $since = now()->subHours(self::SUMMARY_WINDOW_HOURS);
            $recent = fn () => $this->scopedEvents($actor)->where('created_at', '>=', $since);

            // استعلام مجمّع واحد (event, created_at → الفهرس الموجود) بدل جلب السجلات.
            $counts = $recent()
                ->whereIn('event', [...self::FAILED_ATTEMPT_EVENTS, AuthEventRecorder::LOCKOUT, AuthEventRecorder::UNLOCKED, AuthEventRecorder::LOGIN_SUCCEEDED])
                ->select('event', DB::raw('count(*) as total'))
                ->groupBy('event')
                ->pluck('total', 'event');

            $topIps = $recent()
                ->whereIn('event', self::FAILED_ATTEMPT_EVENTS)
                ->whereNotNull('ip_address')
                ->select('ip_address', DB::raw('count(*) as failures'))
                ->groupBy('ip_address')
                ->orderByDesc('failures')
                ->orderBy('ip_address')
                ->limit(self::TOP_IP_LIMIT)
                ->get()
                ->map(fn ($row) => ['ip_address' => (string) $row->ip_address, 'failures' => (int) $row->failures])
                ->all();

            $count = fn (string ...$events) => array_sum(array_map(fn ($e) => (int) ($counts[$e] ?? 0), $events));

            return [
                'window_hours' => self::SUMMARY_WINDOW_HOURS,
                'cards' => [
                    ['key' => 'failed_attempts', 'value' => $count(...self::FAILED_ATTEMPT_EVENTS)],
                    ['key' => 'failed_password_attempts', 'value' => $count(AuthEventRecorder::LOGIN_FAILED)],
                    ['key' => 'failed_two_factor_attempts', 'value' => $count('mfa_challenge_failed')],
                    ['key' => 'lockouts', 'value' => $count(AuthEventRecorder::LOCKOUT)],
                    ['key' => 'unlocks', 'value' => $count(AuthEventRecorder::UNLOCKED)],
                    ['key' => 'successful_logins', 'value' => $count(AuthEventRecorder::LOGIN_SUCCEEDED)],
                    ['key' => 'locked_accounts_now', 'value' => $this->lockedAccountsQuery($actor)->count()],
                ],
                'top_failed_ips' => $topIps,
                'generated_at' => now()->toIso8601String(),
            ];
        });
    }

    public function lockedAccounts(User $actor, int $perPage = 25): LengthAwarePaginator
    {
        return $this->lockedAccountsQuery($actor)
            ->orderByDesc('locked_until')
            ->paginate($perPage)
            ->withQueryString();
    }

    /** @throws ConflictHttpException إن لم يكن الحساب مقفلًا */
    public function unlock(User $target, User $actor, string $reason, Request $request): User
    {
        [$target, $previous] = DB::transaction(function () use ($target) {
            $fresh = User::query()->whereKey($target->getKey())->lockForUpdate()->firstOrFail();

            if (! $fresh->locked_until?->isFuture()) {
                throw new ConflictHttpException('الحساب غير مقفل.');
            }

            $previous = [
                'previous_locked_until' => $fresh->locked_until->toIso8601String(),
                'previous_failed_login_count' => (int) $fresh->failed_login_count,
            ];

            $fresh->forceFill(['failed_login_count' => 0, 'locked_until' => null])->save();

            return [$fresh, $previous];
        });

        $this->recorder->unlocked($target, $actor, $previous, $request);

        $access = $this->resolver->for($actor);
        $sessionId = $this->sessions->current($actor)?->getKey();

        activity('security')
            ->causedBy($actor)
            ->performedOn($target)
            ->tap(function ($activity) use ($request, $access, $sessionId) {
                $activity->context_id = $access->activeContextId;
                $activity->sensitivity = 'sensitive';
                $activity->ip_address = $request->ip();
                $activity->user_agent = $request->userAgent();
                $activity->session_id = $sessionId;
            })
            ->withProperties(['reason' => $reason, 'target' => $target->uuid] + $previous)
            ->event('account_unlocked')
            ->log('Account unlocked by administrator');

        return $target;
    }

    /** أحداث auth_events المرئية للمسؤول. */
    private function scopedEvents(User $actor): Builder
    {
        $query = AuthEvent::query();

        if ($this->hasGlobalScope($actor)) {
            return $query;
        }

        // نطاق دولة/منطقة/مؤسسة: أحداث مستخدمين داخل النطاق فقط (الأحداث بلا مستخدم تُستبعد).
        return $query->whereHas('user', fn (Builder $u) => ScopeGuard::visibleTo($u->withTrashed(), $actor, AuthEventPolicy::PERMISSION));
    }

    private function lockedAccountsQuery(User $actor): Builder
    {
        return ScopeGuard::visibleTo(User::query(), $actor, AuthEventPolicy::PERMISSION)
            ->where('locked_until', '>', now());
    }

    private function hasGlobalScope(User $actor): bool
    {
        foreach ($this->resolver->for($actor)->scopesFor(AuthEventPolicy::PERMISSION) as $scope) {
            if ($scope->type === AccessScope::TYPE_GLOBAL) {
                return true;
            }
        }

        return false;
    }

    /** مفتاح الملخص = النطاقات التي تمنح auth_events.view للمسؤول (مرتبة) → عزل كامل بين النطاقات. */
    private function summaryCacheKey(User $actor): string
    {
        $scopeIds = array_map(
            fn (AccessScope $scope) => (int) $scope->getKey(),
            $this->resolver->for($actor)->scopesFor(AuthEventPolicy::PERMISSION),
        );
        sort($scopeIds);

        return 'security:summary:scopes:'.implode(',', $scopeIds);
    }
}
