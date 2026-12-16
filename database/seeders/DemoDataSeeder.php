<?php

namespace Database\Seeders;

use App\Models\AccessScope;
use App\Models\Country;
use App\Models\NotificationChannel;
use App\Models\NotificationDelivery;
use App\Models\NotificationTemplate;
use App\Models\NotificationType;
use App\Models\Organization;
use App\Models\OrganizationInvitation;
use App\Models\OrganizationMembership;
use App\Models\Region;
use App\Models\Role;
use App\Models\SuccessStory;
use App\Models\User;
use App\Models\UserRegionChange;
use App\Services\Rbac\AccessResolver;
use Database\Seeders\Notifications\NotificationCatalogSeeder;
use Database\Seeders\Notifications\NotificationTemplateSeeder;
use Database\Seeders\Rbac\ContextSeeder;
use Database\Seeders\Rbac\PermissionSeeder;
use Database\Seeders\Rbac\RbacCatalog;
use Database\Seeders\Rbac\RoleSeeder;
use Database\Seeders\Reference\CountryRegionSeeder;
use Database\Seeders\Reference\LanguageSeeder;
use Illuminate\Database\Seeder;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;

class DemoDataSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('DemoDataSeeder is disabled in production.');
        }

        $password = config('demo_data.password');
        if (! is_string($password) || mb_strlen($password) < 12) {
            throw new RuntimeException('Set DEMO_DATA_PASSWORD (at least 12 characters) before running DemoDataSeeder.');
        }

        $this->call([
            LanguageSeeder::class,
            CountryRegionSeeder::class,
            ContextSeeder::class,
            PermissionSeeder::class,
            RoleSeeder::class,
            NotificationCatalogSeeder::class,
            NotificationTemplateSeeder::class,
        ]);

        DB::transaction(function () use ($password): void {
            $syria = Country::query()->where('iso2', 'SY')->firstOrFail();
            $damascus = Region::query()->where('country_id', $syria->id)->where('code', 'SY-DI')->firstOrFail();
            $aleppo = Region::query()->where('country_id', $syria->id)->where('code', 'SY-HL')->firstOrFail();

            $organizations = $this->seedOrganizations($syria, $damascus);
            $users = $this->seedUsers($password, $syria, $damascus, $organizations['learning_hub']);

            foreach ($organizations as $organization) {
                $organization->forceFill([
                    'created_by' => $users['platform_admin']->id,
                    'verified_by' => $users['platform_admin']->id,
                ])->save();
            }

            $this->seedMemberships($organizations, $users);
            $this->seedInvitations($organizations, $users);
            $this->seedNotifications($users);
            $this->seedSuccessStories($organizations, $users, $syria, $damascus);
            $this->seedRegionChanges($users, $syria, $damascus, $aleppo);
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app(AccessResolver::class)->flush();

        $this->command?->info('Demo data is ready: role accounts, organizations, invitations, notifications, stories, and region-change statuses.');
    }

    /**
     * @return array{learning_hub: Organization, community_network: Organization}
     */
    private function seedOrganizations(Country $country, Region $region): array
    {
        $definitions = [
            'learning_hub' => [
                'slug' => 'demo-data-learning-hub',
                'name' => ['ar' => 'مركز العرض التعليمي', 'en' => 'Demo Learning Hub'],
                'type' => 'educational',
                'email' => 'learning-hub@example.test',
                'description' => ['ar' => 'مؤسسة خيالية لبيانات العرض.', 'en' => 'A fictional organization for demo data.'],
            ],
            'community_network' => [
                'slug' => 'demo-data-community-network',
                'name' => ['ar' => 'شبكة العرض المجتمعية', 'en' => 'Demo Community Network'],
                'type' => 'ngo',
                'email' => 'community-network@example.test',
                'description' => ['ar' => 'مؤسسة خيالية لبيانات العرض.', 'en' => 'A fictional organization for demo data.'],
            ],
        ];

        $organizations = [];
        foreach ($definitions as $key => $definition) {
            $organization = Organization::withTrashed()->firstOrNew(['slug' => $definition['slug']]);
            $organization->fill([
                'name' => $definition['name'],
                'slug' => $definition['slug'],
                'type' => $definition['type'],
                'country_id' => $country->id,
                'region_id' => $region->id,
                'email' => $definition['email'],
                'description' => $definition['description'],
            ]);
            $organization->forceFill([
                'status' => 'active',
                'verified_at' => now(),
                'deleted_at' => null,
            ])->save();
            $organizations[$key] = $organization;
        }

        return $organizations;
    }

    /**
     * @return array<string, User>
     */
    private function seedUsers(string $password, Country $country, Region $region, Organization $organization): array
    {
        $globalScope = AccessScope::global();
        $organizationScope = AccessScope::forOrganization($organization);
        $users = [];

        foreach (RbacCatalog::roles() as $roleName => $definition) {
            $role = Role::query()->where('name', $roleName)->whereNull('scope_id')->firstOrFail();
            $scope = in_array('global', $definition['scopes'], true) ? $globalScope : $organizationScope;
            $email = "demo.{$roleName}@example.test";

            $user = User::withTrashed()->firstOrNew(['email' => $email]);
            $user->fill([
                'first_name' => 'Demo',
                'last_name' => Str::headline($roleName),
                'display_name' => $definition['name'][1] . ' Demo',
                'email' => $email,
                'password' => $password,
                'country_id' => $country->id,
                'region_id' => $region->id,
            ]);
            $user->forceFill([
                'status' => 'active',
                'status_changed_at' => now(),
                'email_verified_at' => now(),
                'password_changed_at' => now(),
                'must_change_password' => false,
                'failed_login_count' => 0,
                'locked_until' => null,
                'deleted_at' => null,
            ])->save();

            $this->assignRole($user, $role, $scope);
            $users[$roleName] = $user;
        }

        return $users;
    }

    private function assignRole(User $user, Role $role, AccessScope $scope): void
    {
        $pivotTable = config('permission.table_names.model_has_roles');
        DB::table($pivotTable)
            ->where('model_type', $user->getMorphClass())
            ->where('model_id', $user->id)
            ->delete();
        DB::table('user_contexts')->where('user_id', $user->id)->delete();

        $scopeKey = config('permission.column_names.team_foreign_key');
        DB::table($pivotTable)->insert([
            'role_id' => $role->id,
            'model_type' => $user->getMorphClass(),
            'model_id' => $user->id,
            $scopeKey => $scope->id,
            'granted_by' => null,
            'grant_reason' => 'DemoDataSeeder',
            'expires_at' => null,
            'created_at' => now(),
        ]);

        DB::table('user_contexts')->insert([
            'user_id' => $user->id,
            'context_id' => $role->context_id,
            'status' => 'active',
            'is_default' => true,
            'activated_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @param  array{learning_hub: Organization, community_network: Organization}  $organizations
     * @param  array<string, User>  $users
     */
    private function seedMemberships(array $organizations, array $users): void
    {
        $memberships = [
            [$organizations['learning_hub'], $users['organization_admin'], 'staff'],
            [$organizations['learning_hub'], $users['academic_student'], 'learner'],
            [$organizations['learning_hub'], $users['learner'], 'member'],
            [$organizations['community_network'], $users['program_officer'], 'staff'],
            [$organizations['community_network'], $users['mentor'], 'volunteer'],
            [$organizations['community_network'], $users['vocational_trainee'], 'learner'],
        ];

        foreach ($memberships as [$organization, $user, $type]) {
            OrganizationMembership::query()->updateOrCreate(
                ['organization_id' => $organization->id, 'user_id' => $user->id],
                [
                    'membership_type' => $type,
                    'status' => 'active',
                    'title' => 'Demo ' . Str::headline($type),
                    'joined_at' => now()->subDays(7),
                    'left_at' => null,
                    'added_by' => $users['organization_admin']->id,
                ],
            );
        }
    }

    /**
     * @param  array{learning_hub: Organization, community_network: Organization}  $organizations
     * @param  array<string, User>  $users
     */
    private function seedInvitations(array $organizations, array $users): void
    {
        $learnerRole = Role::query()->where('name', 'learner')->whereNull('scope_id')->firstOrFail();
        $definitions = [
            [
                'key' => 'learning-hub-pending',
                'organization' => $organizations['learning_hub'],
                'email' => 'pending.invitee@example.test',
                'inviter' => $users['organization_admin'],
                'status' => 'pending',
                'accepted_by' => null,
            ],
            [
                'key' => 'community-network-accepted',
                'organization' => $organizations['community_network'],
                'email' => 'accepted.invitee@example.test',
                'inviter' => $users['program_officer'],
                'status' => 'accepted',
                'accepted_by' => $users['vocational_trainee'],
            ],
        ];

        foreach ($definitions as $definition) {
            $tokenHash = hash('sha256', 'demo-data-invitation:' . $definition['key']);
            $invitation = OrganizationInvitation::query()->firstOrNew(['token_hash' => $tokenHash]);
            $invitation->fill([
                'organization_id' => $definition['organization']->id,
                'email' => $definition['email'],
                'phone' => null,
                'membership_type' => 'member',
                'role_id' => $learnerRole->id,
                'token_hash' => $tokenHash,
                'invited_by' => $definition['inviter']->id,
                'expires_at' => now()->addDays(7),
            ]);
            $invitation->forceFill([
                'status' => $definition['status'],
                'accepted_by' => $definition['accepted_by']?->id,
                'accepted_at' => $definition['accepted_by'] ? now()->subDay() : null,
            ])->save();
        }
    }

    /**
     * @param  array<string, User>  $users
     */
    private function seedNotifications(array $users): void
    {
        $inApp = NotificationChannel::query()->where('key', 'in_app')->firstOrFail();
        $definitions = [
            [
                'uuid' => '756b08e8-e2a7-46ef-a5fb-3f9852146b65',
                'user' => $users['learner'],
                'type' => 'admin.announcement',
                'title' => 'إعلان تجريبي',
                'body' => 'هذا إشعار خيالي لبيئة العرض.',
                'read_at' => null,
            ],
            [
                'uuid' => '756b08e8-e2a7-46ef-a5fb-3f9852146b66',
                'user' => $users['academic_student'],
                'type' => 'org.invitation',
                'title' => 'دعوة تجريبية',
                'body' => 'هذه دعوة خيالية لبيئة العرض.',
                'read_at' => now()->subHour(),
            ],
            [
                'uuid' => '756b08e8-e2a7-46ef-a5fb-3f9852146b67',
                'user' => $users['platform_admin'],
                'type' => 'security.new_login',
                'title' => 'نشاط تجريبي',
                'body' => 'هذا سجل خيالي لبيئة العرض.',
                'read_at' => null,
            ],
        ];

        foreach ($definitions as $definition) {
            $type = NotificationType::query()->where('key', $definition['type'])->firstOrFail();
            $template = NotificationTemplate::query()
                ->where('notification_type_id', $type->id)
                ->where('channel_id', $inApp->id)
                ->where('language_id', DB::table('languages')->where('code', 'ar')->value('id'))
                ->first();

            $notification = $definition['user']->notifications()->updateOrCreate(
                ['id' => $definition['uuid']],
                [
                    'type' => DatabaseNotification::class,
                    'data' => [
                        'category' => $type->category,
                        'type' => $type->key,
                        'title' => $definition['title'],
                        'body' => $definition['body'],
                        'action_url' => null,
                    ],
                    'read_at' => $definition['read_at'],
                ],
            );

            NotificationDelivery::query()->updateOrCreate(
                ['notification_uuid' => $notification->id],
                [
                    'user_id' => $definition['user']->id,
                    'notification_type_id' => $type->id,
                    'channel_id' => $inApp->id,
                    'template_id' => $template?->id,
                    'status' => 'delivered',
                    'attempts' => 1,
                    'provider' => 'demo',
                    'sent_at' => now(),
                    'delivered_at' => now(),
                    'failed_at' => null,
                ],
            );
        }
    }

    /**
     * @param  array{learning_hub: Organization, community_network: Organization}  $organizations
     * @param  array<string, User>  $users
     */
    private function seedSuccessStories(array $organizations, array $users, Country $country, Region $region): void
    {
        $definitions = [
            ['uuid' => 'a13e35b4-9ee5-48ef-8986-a1bb96d88901', 'status' => 'draft', 'consent' => 'pending', 'subject' => 'learner', 'organization' => 'learning_hub'],
            ['uuid' => 'a13e35b4-9ee5-48ef-8986-a1bb96d88902', 'status' => 'in_review', 'consent' => 'pending', 'subject' => 'academic_student', 'organization' => 'learning_hub'],
            ['uuid' => 'a13e35b4-9ee5-48ef-8986-a1bb96d88903', 'status' => 'published', 'consent' => 'granted', 'subject' => 'mentor', 'organization' => 'community_network'],
            ['uuid' => 'a13e35b4-9ee5-48ef-8986-a1bb96d88904', 'status' => 'archived', 'consent' => 'withdrawn', 'subject' => 'vocational_trainee', 'organization' => 'community_network'],
        ];

        foreach ($definitions as $index => $definition) {
            $publishedAt = in_array($definition['status'], ['published', 'archived'], true)
                ? now()->subDays(10 - $index)
                : null;
            $story = SuccessStory::withTrashed()->firstOrNew(['uuid' => $definition['uuid']]);
            $story->forceFill([
                'title' => ['ar' => 'قصة عرض تجريبية ' . ($index + 1), 'en' => 'Demo success story ' . ($index + 1)],
                'summary' => ['ar' => 'ملخص خيالي لبيانات الاختبار.', 'en' => 'A fictional summary for testing.'],
                'body' => ['ar' => 'هذه قصة خيالية بالكامل مخصصة لبيئة العرض.', 'en' => 'This is entirely fictional demo content.'],
                'subject_user_id' => $users[$definition['subject']]->id,
                'organization_id' => $organizations[$definition['organization']]->id,
                'country_id' => $country->id,
                'region_id' => $region->id,
                'consent_status' => $definition['consent'],
                'consent_recorded_at' => $definition['consent'] === 'pending' ? null : now()->subDays(12),
                'consent_recorded_by' => $definition['consent'] === 'pending' ? null : $users['platform_admin']->id,
                'status' => $definition['status'],
                'published_at' => $publishedAt,
                'created_by' => $users['content_creator']->id,
                'reviewed_by' => in_array($definition['status'], ['published', 'archived'], true)
                    ? $users['platform_admin']->id
                    : null,
                'deleted_at' => null,
            ])->save();
        }
    }

    /**
     * @param  array<string, User>  $users
     */
    private function seedRegionChanges(array $users, Country $country, Region $oldRegion, Region $newRegion): void
    {
        $reviewerId = $users['platform_admin']->id;
        $definitions = [
            ['uuid' => 'cc2d820d-8a7f-4f34-9914-1b693d2a4001', 'status' => 'pending', 'requester' => 'learner'],
            ['uuid' => 'cc2d820d-8a7f-4f34-9914-1b693d2a4002', 'status' => 'approved', 'requester' => 'academic_student'],
            ['uuid' => 'cc2d820d-8a7f-4f34-9914-1b693d2a4003', 'status' => 'rejected', 'requester' => 'instructor'],
            ['uuid' => 'cc2d820d-8a7f-4f34-9914-1b693d2a4004', 'status' => 'applied', 'requester' => 'mentor'],
        ];

        foreach ($definitions as $index => $definition) {
            $requester = $users[$definition['requester']];
            $reviewed = $definition['status'] !== 'pending';
            $createdAt = now()->subDays($index + 1);
            $change = UserRegionChange::query()->firstOrNew(['uuid' => $definition['uuid']]);
            $change->forceFill([
                'user_id' => $requester->id,
                'old_country_id' => $country->id,
                'old_region_id' => $oldRegion->id,
                'new_country_id' => $country->id,
                'new_region_id' => $newRegion->id,
                'reason' => 'بيانات خيالية لعرض حالة طلب تغيير المنطقة.',
                'status' => $definition['status'],
                'requested_by' => $requester->id,
                'reviewed_by' => $reviewed ? $reviewerId : null,
                'reviewed_at' => $reviewed ? $createdAt->copy()->addHours(4) : null,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ])->save();

            if ($definition['status'] === 'applied') {
                $requester->forceFill([
                    'country_id' => $country->id,
                    'region_id' => $newRegion->id,
                ])->save();
            }
        }
    }
}
