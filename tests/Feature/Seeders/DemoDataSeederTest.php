<?php

namespace Tests\Feature\Seeders;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoDataSeeder;
use Database\Seeders\Rbac\RbacCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class DemoDataSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_data_seeder_is_blocked_in_production(): void
    {
        $this->app['env'] = 'production';
        $this->expectException(RuntimeException::class);

        (new DemoDataSeeder)->run();
    }

    public function test_default_database_seeder_does_not_create_demo_data(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertDatabaseMissing('users', ['email' => 'demo.learner@example.test']);
        $this->assertDatabaseMissing('organizations', ['slug' => 'demo-data-learning-hub']);
    }

    public function test_demo_data_seeder_creates_repeatable_fictional_records_for_every_role(): void
    {
        $password = Str::random(24);
        config(['demo_data.password' => $password]);

        $this->artisan('db:seed', ['--class' => 'DemoDataSeeder', '--force' => true])
            ->assertExitCode(0);

        $this->assertSame(14, User::query()->count());
        $this->assertTrue(Hash::check(
            $password,
            User::query()->where('email', 'demo.learner@example.test')->firstOrFail()->password,
        ));
        $assignedRoles = DB::table(config('permission.table_names.model_has_roles'))
            ->join(config('permission.table_names.roles'), 'roles.id', '=', 'model_has_roles.role_id')
            ->where('grant_reason', 'DemoDataSeeder')
            ->pluck('roles.name')
            ->all();
        $this->assertEqualsCanonicalizing(array_keys(RbacCatalog::roles()), $assignedRoles);

        $this->assertDatabaseCount('organizations', 2);
        $this->assertDatabaseCount('organization_memberships', 6);
        $this->assertDatabaseCount('organization_invitations', 2);
        $this->assertDatabaseCount('notifications', 3);
        $this->assertDatabaseCount('notification_deliveries', 3);
        $this->assertDatabaseCount('success_stories', 4);
        $this->assertDatabaseCount('user_region_changes', 4);
        $this->assertEqualsCanonicalizing(
            ['pending', 'approved', 'rejected', 'applied'],
            DB::table('user_region_changes')->pluck('status')->all(),
        );

        $this->artisan('db:seed', ['--class' => 'DemoDataSeeder', '--force' => true])
            ->assertExitCode(0);

        $this->assertSame(14, User::query()->count());
        $this->assertDatabaseCount('organizations', 2);
        $this->assertDatabaseCount('organization_memberships', 6);
        $this->assertDatabaseCount('organization_invitations', 2);
        $this->assertDatabaseCount('notifications', 3);
        $this->assertDatabaseCount('notification_deliveries', 3);
        $this->assertDatabaseCount('success_stories', 4);
        $this->assertDatabaseCount('user_region_changes', 4);
    }
}
