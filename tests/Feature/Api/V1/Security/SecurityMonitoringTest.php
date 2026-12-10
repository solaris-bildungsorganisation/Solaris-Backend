<?php

namespace Tests\Feature\Api\V1\Security;

use App\Models\AccessScope;
use App\Models\AuthEvent;
use App\Models\Country;
use App\Models\User;
use App\Services\Auth\AuthEventRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\InteractsWithRbac;
use Tests\Concerns\InteractsWithTwoFactor;
use Tests\TestCase;

/**
 * SEC-06 — مراقبة الأمان وفك قفل الحسابات:
 * GET /admin/security/{events,summary,locked-accounts} (auth_events.view) · POST /admin/users/{user}/unlock (users.update_status, MFA).
 */
class SecurityMonitoringTest extends TestCase
{
    use InteractsWithRbac, InteractsWithTwoFactor, RefreshDatabase;

    private Country $sy;

    private Country $jo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
        $this->travelTo(now()->startOfMinute());
        $this->withoutMiddleware(ThrottleRequests::class);
        config(['solaris.mfa.mode' => 'warn', 'solaris.mfa.enforce' => false, 'solaris.mfa.required_for_admins' => false]);

        $this->sy = $this->makeCountry('SY');
        $this->jo = $this->makeCountry('JO');
    }

    // ───────────── helpers ─────────────

    private function event(?User $user, string $event, array $attributes = []): AuthEvent
    {
        $row = new AuthEvent;
        $row->forceFill([
            'user_id' => $user?->getKey(),
            'event' => $event,
            'identifier_hash' => $attributes['identifier_hash'] ?? null,
            'ip_address' => $attributes['ip_address'] ?? '198.51.100.1',
            'user_agent' => 'phpunit',
            'metadata' => $attributes['metadata'] ?? null,
            'created_at' => $attributes['created_at'] ?? now(),
        ])->save();

        return $row;
    }

    private function globalAdmin(): User
    {
        return $this->userWithRole('platform_admin');
    }

    private function globalToken(?User $admin = null): string
    {
        return $this->loginAs($admin ?? $this->globalAdmin(), null, 'administration');
    }

    /** مسؤول منصة بنطاق دولة سوريا + توكن بسياق/نطاق فعّالين. */
    private function syriaAdminToken(): string
    {
        $scope = AccessScope::forCountry($this->sy);
        $admin = $this->userWithRole('platform_admin', $scope, ['country_id' => $this->sy->id]);

        return $this->loginAs($admin, $scope, 'administration');
    }

    private function locked(array $attributes = []): User
    {
        return User::factory()->create($attributes + [
            'failed_login_count' => 5,
            'locked_until' => now()->addMinutes(15),
        ]);
    }

    private function card(array $summary, string $key): int
    {
        return collect($summary['data']['cards'])->firstWhere('key', $key)['value'];
    }

    // ───────────── Authorization ─────────────

    public function test_learner_gets_403_on_every_security_endpoint(): void
    {
        $learner = $this->userWithRole('learner');
        $target = $this->locked();
        $token = $this->loginAs($learner);

        $this->withToken($token)->getJson('/api/v1/admin/security/events')->assertForbidden();
        $this->withToken($token)->getJson('/api/v1/admin/security/summary')->assertForbidden();
        $this->withToken($token)->getJson('/api/v1/admin/security/locked-accounts')->assertForbidden();
        $this->withToken($token)
            ->postJson("/api/v1/admin/users/{$target->uuid}/unlock", ['reason' => 'please unlock'])
            ->assertForbidden();

        $this->assertTrue($target->refresh()->locked_until->isFuture(), 'لا يتغير شيء برفض الصلاحية');
    }

    public function test_guest_gets_401(): void
    {
        $this->getJson('/api/v1/admin/security/events')->assertUnauthorized();
        $this->getJson('/api/v1/admin/security/summary')->assertUnauthorized();
        $this->getJson('/api/v1/admin/security/locked-accounts')->assertUnauthorized();
        $this->postJson('/api/v1/admin/users/'.User::factory()->create()->uuid.'/unlock', ['reason' => 'x x x'])
            ->assertUnauthorized();
    }

    // ───────────── GET /admin/security/events ─────────────

    public function test_global_admin_sees_all_events_including_ones_without_user(): void
    {
        $syrian = User::factory()->create(['country_id' => $this->sy->id]);
        $this->event($syrian, 'login_failed', ['metadata' => ['reason' => 'invalid_password']]);
        $hash = AuthEventRecorder::hashIdentifier('ghost@example.test');
        $this->event(null, 'login_failed', ['identifier_hash' => $hash]);

        $response = $this->withToken($this->globalToken())
            ->getJson('/api/v1/admin/security/events?event=login_failed')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonStructure(['data' => [['event', 'user', 'identifier_hash', 'ip_address', 'user_agent', 'metadata', 'created_at']], 'links', 'meta']);

        $rows = collect($response->json('data'));
        $anonymous = $rows->firstWhere('user', null);
        $this->assertSame($hash, $anonymous['identifier_hash'], 'identifier_hash يُعرض كما هو');

        $owned = $rows->firstWhere('user.uuid', $syrian->uuid);
        $this->assertSame(['uuid', 'display_name'], array_keys($owned['user']), 'لا بريد ولا هاتف ولا id داخلي للمستخدم');
        $this->assertArrayNotHasKey('id', $owned);
        $this->assertStringNotContainsString($syrian->email, $response->getContent());
    }

    public function test_super_admin_sees_every_event_and_summary(): void
    {
        $jordanian = User::factory()->create(['country_id' => $this->jo->id]);
        $this->event($jordanian, 'login_failed');
        $this->event(null, 'login_failed', ['identifier_hash' => AuthEventRecorder::hashIdentifier('nobody@example.test')]);
        $token = $this->loginAs($this->userWithRole('super_admin'), null, 'administration');

        $this->withToken($token)->getJson('/api/v1/admin/security/events')->assertOk()->assertJsonCount(2, 'data');
        $summary = $this->withToken($token)->getJson('/api/v1/admin/security/summary')->assertOk()->json();
        $this->assertSame(2, $this->card($summary, 'failed_attempts'));
    }

    public function test_country_scoped_admin_does_not_see_another_countrys_events(): void
    {
        $syrian = User::factory()->create(['country_id' => $this->sy->id]);
        $jordanian = User::factory()->create(['country_id' => $this->jo->id]);
        $this->event($syrian, 'login_failed');
        $this->event($jordanian, 'login_failed');
        $this->event($jordanian, 'lockout');
        $this->event(null, 'login_failed', ['identifier_hash' => AuthEventRecorder::hashIdentifier('nobody@example.test')]);

        $token = $this->syriaAdminToken();

        $response = $this->withToken($token)->getJson('/api/v1/admin/security/events')->assertOk();
        $uuids = collect($response->json('data'))->pluck('user.uuid')->all();

        // أحداث سوريا فقط (حدث الدخول الناجح للمسؤول نفسه غير موجود هنا لأن loginAs لا يمر بـ /auth/login).
        $this->assertSame([$syrian->uuid], array_values(array_unique($uuids)));
        $this->assertNotContains(null, $uuids, 'الأحداث بلا مستخدم للنطاق العام فقط');
        $this->assertNotContains($jordanian->uuid, $uuids);

        // ولا يستطيع الالتفاف بفلتر user على مستخدم خارج نطاقه.
        $this->withToken($token)
            ->getJson("/api/v1/admin/security/events?user={$jordanian->uuid}")
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_region_scoped_admin_sees_only_its_region_subtree(): void
    {
        $damascus = $this->makeRegion($this->sy);
        $district = $this->makeRegion($this->sy, $damascus);
        $aleppo = $this->makeRegion($this->sy);
        $inDistrict = User::factory()->create(['country_id' => $this->sy->id, 'region_id' => $district->id]);
        $inAleppo = User::factory()->create(['country_id' => $this->sy->id, 'region_id' => $aleppo->id]);
        $this->event($inDistrict, 'login_failed');
        $this->event($inAleppo, 'login_failed');

        $scope = AccessScope::forRegion($damascus);
        $admin = $this->userWithRole('platform_admin', $scope, ['country_id' => $this->sy->id, 'region_id' => $damascus->id]);

        $this->withToken($this->loginAs($admin, $scope, 'administration'))
            ->getJson('/api/v1/admin/security/events')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.user.uuid', $inDistrict->uuid);
    }

    public function test_event_filters(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $this->event($alice, 'login_failed', ['ip_address' => '203.0.113.7', 'created_at' => now()->subDays(3)]);
        $this->event($alice, 'lockout', ['ip_address' => '203.0.113.7']);
        $this->event($bob, 'login_failed', ['ip_address' => '203.0.113.8']);
        $token = $this->globalToken();

        $this->withToken($token)->getJson('/api/v1/admin/security/events?event=lockout')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.user.uuid', $alice->uuid);

        $this->withToken($token)->getJson("/api/v1/admin/security/events?user={$bob->uuid}")
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.event', 'login_failed');

        $this->withToken($token)->getJson('/api/v1/admin/security/events?ip=203.0.113.7')
            ->assertOk()->assertJsonCount(2, 'data');

        $from = urlencode(now()->subDay()->toIso8601String());
        $this->withToken($token)->getJson("/api/v1/admin/security/events?ip=203.0.113.7&from={$from}")
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.event', 'lockout');

        $to = urlencode(now()->subDay()->toIso8601String());
        $this->withToken($token)->getJson("/api/v1/admin/security/events?to={$to}")
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.event', 'login_failed');

        $this->withToken($token)->getJson('/api/v1/admin/security/events?per_page=1')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 3)
            ->assertJsonPath('data.0.event', 'login_failed', 'الأحدث أولًا');
    }

    public function test_invalid_event_filters_are_rejected(): void
    {
        $token = $this->globalToken();

        $this->withToken($token)->getJson('/api/v1/admin/security/events?event=drop_table')
            ->assertUnprocessable()->assertJsonValidationErrors('event');
        $this->withToken($token)->getJson('/api/v1/admin/security/events?user=not-a-uuid')
            ->assertUnprocessable()->assertJsonValidationErrors('user');
        $this->withToken($token)->getJson('/api/v1/admin/security/events?ip=999.1.1.1')
            ->assertUnprocessable()->assertJsonValidationErrors('ip');
        $this->withToken($token)->getJson('/api/v1/admin/security/events?from=2026-12-05&to=2026-12-01')
            ->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->withToken($token)->getJson('/api/v1/admin/security/events?per_page=500')
            ->assertUnprocessable()->assertJsonValidationErrors('per_page');
    }

    // ───────────── GET /admin/security/summary ─────────────

    public function test_summary_counts_are_correct(): void
    {
        $alice = User::factory()->create();
        $bob = $this->locked();
        User::factory()->create(['failed_login_count' => 5, 'locked_until' => now()->subMinute()]); // قفل منتهٍ

        foreach (range(1, 3) as $i) {
            $this->event($alice, 'login_failed', ['ip_address' => '203.0.113.1']);
        }
        $this->event(null, 'login_failed', ['ip_address' => '203.0.113.2', 'identifier_hash' => AuthEventRecorder::hashIdentifier('x@example.test')]);
        $this->event($bob, 'mfa_challenge_failed', ['ip_address' => '203.0.113.2']);
        $this->event($bob, 'mfa_challenge_failed', ['ip_address' => '203.0.113.3']);
        $this->event($bob, 'lockout');
        $this->event($alice, 'unlocked');
        $this->event($alice, 'login_succeeded');
        $this->event($alice, 'mfa_enabled'); // لا يدخل في أي بطاقة
        // خارج نافذة 24 ساعة:
        $this->event($alice, 'login_failed', ['ip_address' => '203.0.113.9', 'created_at' => now()->subHours(25)]);
        $this->event($bob, 'lockout', ['created_at' => now()->subHours(25)]);

        $summary = $this->withToken($this->globalToken())
            ->getJson('/api/v1/admin/security/summary')
            ->assertOk()
            ->assertJsonPath('data.window_hours', 24)
            ->json();

        $this->assertSame(6, $this->card($summary, 'failed_attempts'));
        $this->assertSame(4, $this->card($summary, 'failed_password_attempts'));
        $this->assertSame(2, $this->card($summary, 'failed_two_factor_attempts'));
        $this->assertSame(1, $this->card($summary, 'lockouts'));
        $this->assertSame(1, $this->card($summary, 'unlocks'));
        $this->assertSame(1, $this->card($summary, 'successful_logins'));
        $this->assertSame(1, $this->card($summary, 'locked_accounts_now'));

        $this->assertSame([
            ['ip_address' => '203.0.113.1', 'failures' => 3],
            ['ip_address' => '203.0.113.2', 'failures' => 2],
            ['ip_address' => '203.0.113.3', 'failures' => 1],
        ], $summary['data']['top_failed_ips']);
    }

    public function test_summary_top_ips_is_limited_to_ten(): void
    {
        $user = User::factory()->create();
        foreach (range(1, 12) as $i) {
            $this->event($user, 'login_failed', ['ip_address' => "203.0.113.{$i}"]);
        }

        $this->withToken($this->globalToken())
            ->getJson('/api/v1/admin/security/summary')
            ->assertOk()
            ->assertJsonCount(10, 'data.top_failed_ips');
    }

    public function test_summary_is_scope_isolated_including_the_cache(): void
    {
        $syrian = User::factory()->create(['country_id' => $this->sy->id]);
        $jordanian = User::factory()->create(['country_id' => $this->jo->id, 'failed_login_count' => 5, 'locked_until' => now()->addMinutes(15)]);
        $this->event($syrian, 'login_failed', ['ip_address' => '203.0.113.10']);
        $this->event($jordanian, 'login_failed', ['ip_address' => '203.0.113.20']);
        $this->event($jordanian, 'lockout');
        $this->event(null, 'login_failed', ['ip_address' => '203.0.113.30']);

        // العام أولًا ليملأ الـ cache — يجب ألا يتسرّب إلى مسؤول الدولة.
        $global = $this->withToken($this->globalToken())->getJson('/api/v1/admin/security/summary')->assertOk()->json();
        $this->assertSame(3, $this->card($global, 'failed_attempts'));
        $this->assertSame(1, $this->card($global, 'locked_accounts_now'));

        $syria = $this->withToken($this->syriaAdminToken())->getJson('/api/v1/admin/security/summary')->assertOk()->json();
        $this->assertSame(1, $this->card($syria, 'failed_attempts'));
        $this->assertSame(0, $this->card($syria, 'lockouts'));
        $this->assertSame(0, $this->card($syria, 'locked_accounts_now'));
        $this->assertSame([['ip_address' => '203.0.113.10', 'failures' => 1]], $syria['data']['top_failed_ips']);
    }

    public function test_summary_is_cached_for_sixty_seconds(): void
    {
        $user = User::factory()->create();
        $this->event($user, 'login_failed');
        $token = $this->globalToken();

        $first = $this->withToken($token)->getJson('/api/v1/admin/security/summary')->json();
        $this->assertSame(1, $this->card($first, 'failed_attempts'));

        $this->event($user, 'login_failed');
        $this->travel(30)->seconds();
        $cached = $this->withToken($token)->getJson('/api/v1/admin/security/summary')->json();
        $this->assertSame(1, $this->card($cached, 'failed_attempts'), 'ضمن 60 ثانية: من الـ cache');

        $this->travel(31)->seconds();
        $fresh = $this->withToken($token)->getJson('/api/v1/admin/security/summary')->json();
        $this->assertSame(2, $this->card($fresh, 'failed_attempts'));
    }

    // ───────────── GET /admin/security/locked-accounts ─────────────

    public function test_locked_accounts_lists_only_currently_locked_users_in_scope(): void
    {
        $lockedSy = $this->locked(['country_id' => $this->sy->id]);
        $lockedJo = $this->locked(['country_id' => $this->jo->id]);
        User::factory()->create(['country_id' => $this->sy->id, 'failed_login_count' => 5, 'locked_until' => now()->subMinute()]);
        User::factory()->create(['country_id' => $this->sy->id]);

        $global = $this->withToken($this->globalToken())
            ->getJson('/api/v1/admin/security/locked-accounts')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonStructure(['data' => [['uuid', 'display_name', 'status', 'failed_login_count', 'locked_until', 'last_login_at']], 'meta']);
        $this->assertEqualsCanonicalizing([$lockedSy->uuid, $lockedJo->uuid], collect($global->json('data'))->pluck('uuid')->all());
        $this->assertStringNotContainsString($lockedSy->email, $global->getContent());

        $this->withToken($this->syriaAdminToken())
            ->getJson('/api/v1/admin/security/locked-accounts')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.uuid', $lockedSy->uuid)
            ->assertJsonPath('data.0.failed_login_count', 5);
    }

    // ───────────── POST /admin/users/{user}/unlock ─────────────

    public function test_unlock_allows_login_immediately(): void
    {
        $user = User::factory()->create();
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/login', ['identifier' => $user->email, 'password' => 'Wrong-Password-1!'])->assertUnauthorized();
        }
        $this->assertTrue($user->refresh()->locked_until->isFuture());
        $this->postJson('/api/v1/auth/login', ['identifier' => $user->email, 'password' => self::PASSWORD])
            ->assertUnauthorized(); // مقفل حتى بكلمة المرور الصحيحة (R04-06)

        $this->withToken($this->globalToken())
            ->postJson("/api/v1/admin/users/{$user->uuid}/unlock", ['reason' => 'Identity verified by support'])
            ->assertOk()
            ->assertJsonPath('data.uuid', $user->uuid)
            ->assertJsonPath('data.failed_login_count', 0)
            ->assertJsonPath('data.locked_until', null);

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/login', ['identifier' => $user->email, 'password' => self::PASSWORD])
            ->assertOk()
            ->assertJsonStructure(['access_token']);
    }

    public function test_unlock_records_auth_event_and_activity_log_with_reason(): void
    {
        $admin = $this->globalAdmin();
        $target = $this->locked();
        $lockedUntil = $target->locked_until->toIso8601String();

        $this->withToken($this->globalToken($admin))
            ->postJson("/api/v1/admin/users/{$target->uuid}/unlock", ['reason' => 'Verified by phone call'])
            ->assertOk();

        $target->refresh();
        $this->assertNull($target->locked_until);
        $this->assertSame(0, $target->failed_login_count);

        $events = AuthEvent::query()->where('user_id', $target->id)->where('event', 'unlocked')->get();
        $this->assertCount(1, $events);
        $this->assertSame($admin->uuid, $events[0]->metadata['unlocked_by']);
        $this->assertSame(5, $events[0]->metadata['previous_failed_login_count']);
        $this->assertSame($lockedUntil, $events[0]->metadata['previous_locked_until']);
        $this->assertArrayNotHasKey('reason', $events[0]->metadata, 'السبب في activity_log فقط');

        $log = DB::table('activity_log')->where('log_name', 'security')->where('event', 'account_unlocked')->first();
        $this->assertNotNull($log);
        $this->assertSame($admin->id, (int) $log->causer_id);
        $this->assertSame($target->id, (int) $log->subject_id);
        $this->assertSame('sensitive', $log->sensitivity);
        $properties = json_decode($log->properties, true);
        $this->assertSame('Verified by phone call', $properties['reason']);
        $this->assertSame($target->uuid, $properties['target']);
    }

    public function test_unlock_without_reason_is_rejected(): void
    {
        $target = $this->locked();
        $token = $this->globalToken();

        $this->withToken($token)->postJson("/api/v1/admin/users/{$target->uuid}/unlock", [])
            ->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->withToken($token)->postJson("/api/v1/admin/users/{$target->uuid}/unlock", ['reason' => '  '])
            ->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->withToken($token)->postJson("/api/v1/admin/users/{$target->uuid}/unlock", ['reason' => str_repeat('x', 501)])
            ->assertUnprocessable()->assertJsonValidationErrors('reason');

        $this->assertTrue($target->refresh()->locked_until->isFuture());
        $this->assertSame(0, AuthEvent::query()->where('event', 'unlocked')->count());
    }

    public function test_admin_cannot_unlock_own_account(): void
    {
        $admin = $this->globalAdmin();
        $token = $this->globalToken($admin);
        $admin->forceFill(['failed_login_count' => 5, 'locked_until' => now()->addMinutes(15)])->save();

        $this->withToken($token)
            ->postJson("/api/v1/admin/users/{$admin->uuid}/unlock", ['reason' => 'unlock myself please'])
            ->assertForbidden();

        $this->assertTrue($admin->refresh()->locked_until->isFuture());
    }

    public function test_unlock_outside_scope_is_404(): void
    {
        $jordanian = $this->locked(['country_id' => $this->jo->id]);

        $this->withToken($this->syriaAdminToken())
            ->postJson("/api/v1/admin/users/{$jordanian->uuid}/unlock", ['reason' => 'out of scope attempt'])
            ->assertNotFound();

        $this->assertTrue($jordanian->refresh()->locked_until->isFuture());
    }

    public function test_country_admin_unlocks_user_inside_its_country(): void
    {
        $syrian = $this->locked(['country_id' => $this->sy->id]);

        $this->withToken($this->syriaAdminToken())
            ->postJson("/api/v1/admin/users/{$syrian->uuid}/unlock", ['reason' => 'in scope unlock'])
            ->assertOk();

        $this->assertNull($syrian->refresh()->locked_until);
    }

    public function test_unlock_respects_rank_hierarchy(): void
    {
        $token = $this->globalToken();
        $superAdmin = $this->userWithRole('super_admin', null, ['failed_login_count' => 5, 'locked_until' => now()->addMinutes(15)]);
        $peer = $this->userWithRole('platform_admin', null, ['failed_login_count' => 5, 'locked_until' => now()->addMinutes(15)]);

        $this->withToken($token)->postJson("/api/v1/admin/users/{$superAdmin->uuid}/unlock", ['reason' => 'rank test one'])
            ->assertForbidden();
        $this->withToken($token)->postJson("/api/v1/admin/users/{$peer->uuid}/unlock", ['reason' => 'rank test two'])
            ->assertForbidden();

        $this->assertTrue($superAdmin->refresh()->locked_until->isFuture());
        $this->assertTrue($peer->refresh()->locked_until->isFuture());
    }

    public function test_unlocking_an_account_that_is_not_locked_is_409(): void
    {
        $notLocked = User::factory()->create();
        $expired = User::factory()->create(['failed_login_count' => 5, 'locked_until' => now()->subMinute()]);
        $token = $this->globalToken();

        $this->withToken($token)->postJson("/api/v1/admin/users/{$notLocked->uuid}/unlock", ['reason' => 'nothing to unlock'])
            ->assertStatus(409);
        $this->withToken($token)->postJson("/api/v1/admin/users/{$expired->uuid}/unlock", ['reason' => 'lock already expired'])
            ->assertStatus(409);

        $this->assertSame(0, AuthEvent::query()->where('event', 'unlocked')->count());
        $this->assertSame(0, DB::table('activity_log')->where('event', 'account_unlocked')->count());
    }

    public function test_unknown_user_is_404(): void
    {
        $this->withToken($this->globalToken())
            ->postJson('/api/v1/admin/users/00000000-0000-4000-8000-000000000000/unlock', ['reason' => 'missing user'])
            ->assertNotFound();
    }

    public function test_unlock_requires_step_up_when_mfa_is_enforced(): void
    {
        config(['solaris.mfa.enforce' => true]);
        $admin = $this->globalAdmin();
        [$secret] = $this->enableTwoFactor($admin);
        $target = $this->locked();
        $token = $this->globalToken($admin);

        $this->withToken($token)
            ->postJson("/api/v1/admin/users/{$target->uuid}/unlock", ['reason' => 'needs mfa first'])
            ->assertForbidden()
            ->assertJsonPath('code', 'mfa_required');
        $this->assertTrue($target->refresh()->locked_until->isFuture());

        $this->withToken($token)->postJson('/api/v1/me/2fa/verify', ['code' => $this->totp($secret)])->assertOk();

        $this->withToken($token)
            ->postJson("/api/v1/admin/users/{$target->uuid}/unlock", ['reason' => 'after step-up'])
            ->assertOk();
        $this->assertNull($target->refresh()->locked_until);
    }

    public function test_reading_does_not_require_mfa_step_up(): void
    {
        config(['solaris.mfa.enforce' => true]);
        $token = $this->globalToken();

        // auth_events.view ليست requires_mfa — القراءة متاحة دون step-up.
        $this->withToken($token)->getJson('/api/v1/admin/security/events')->assertOk();
        $this->withToken($token)->getJson('/api/v1/admin/security/summary')->assertOk();
        $this->withToken($token)->getJson('/api/v1/admin/security/locked-accounts')->assertOk();
    }
}
