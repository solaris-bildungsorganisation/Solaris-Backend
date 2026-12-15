<?php

namespace Tests\Unit\Services\Rbac;

use App\Models\AccessScope;
use App\Services\Rbac\EffectiveAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithRbac;
use Tests\TestCase;

class EffectiveAccessTest extends TestCase
{
    use InteractsWithRbac, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
    }

    public function test_scope_grants_and_role_summaries_only_include_counted_roles(): void
    {
        $global = $this->globalScope();
        $country = AccessScope::forCountry($this->makeCountry('SY'));
        $globalId = (int) $global->getKey();
        $countryId = (int) $country->getKey();

        $access = new EffectiveAccess(
            userId: 1,
            active: true,
            activeScope: $country,
            activeContextId: null,
            activeContextKey: null,
            superAdmin: false,
            grants: [
                'users.view' => [$globalId, $countryId],
                'roles.assign' => [$countryId],
            ],
            scopes: [$globalId => $global, $countryId => $country],
            roles: [
                ['name' => 'platform_admin', 'rank' => 90, 'scope_id' => $globalId, 'counted' => true, 'permissions' => ['users.view']],
                ['name' => 'program_officer', 'rank' => 50, 'scope_id' => $countryId, 'counted' => true, 'permissions' => ['roles.assign']],
                ['name' => 'program_officer', 'rank' => 40, 'scope_id' => $countryId, 'counted' => true, 'permissions' => ['users.view']],
                ['name' => 'learner', 'rank' => 10, 'scope_id' => $countryId, 'counted' => false, 'permissions' => ['roles.assign']],
            ],
        );

        config(['solaris.global_scope_id' => $globalId]);

        $this->assertSame([$global, $country], $access->scopesFor('users.view'));
        $this->assertSame([], $access->scopesFor('missing.permission'));
        $this->assertTrue($access->hasGlobally('users.view'));
        $this->assertFalse($access->hasGlobally('roles.assign'));
        $this->assertSame(50, $access->highestRankIn($countryId));
        $this->assertSame(50, $access->highestRankIn($countryId, 'roles.assign'));
        $this->assertSame(0, $access->highestRankIn($countryId, 'missing.permission'));
        $this->assertSame(['program_officer'], $access->roleNamesIn($countryId));
        $this->assertSame(['platform_admin'], $access->roleNamesIn($globalId));
    }
}
