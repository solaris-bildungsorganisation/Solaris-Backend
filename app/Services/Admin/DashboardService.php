<?php

namespace App\Services\Admin;

use App\Models\AccountTypeRequest;
use App\Models\Organization;
use App\Models\OrganizationInvitation;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Models\UserRegionChange;
use App\Policies\ScopeGuard;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

class DashboardService
{
    private const CACHE_TTL_MINUTES = 5;

    public function adminDashboard(User $user): array
    {
        $permission = 'dashboard.view';
        $cacheKey = $this->cacheKey($user, $permission, 'admin-dashboard');

        return Cache::remember($cacheKey, now()->addMinutes(self::CACHE_TTL_MINUTES), function () use ($user, $permission): array {
            $now = now();
            $periodStart = $now->copy()->subDays(30);

            $usersByStatus = $this->groupedCounts(
                User::query()->visibleTo($user, $permission),
                'status',
            );

            $registrations = User::query()
                ->visibleTo($user, $permission)
                ->whereBetween('created_at', [$periodStart, $now])
                ->count();
            $registrationsLast7Days = User::query()
                ->visibleTo($user, $permission)
                ->whereBetween('created_at', [$now->copy()->subDays(7), $now])
                ->count();

            $activeOrganizations = Organization::query()
                ->visibleTo($user, $permission)
                ->where('status', 'active')
                ->count();

            $pendingAccountTypeRequests = AccountTypeRequest::query()
                ->visibleTo($user, $permission)
                ->whereIn('status', ['pending', 'under_review'])
                ->count();

            $pendingRegionChanges = $this->visibleQuery(
                UserRegionChange::query(),
                $user,
                $permission,
            )->where('status', 'pending')->count();

            return [
                'cards' => [
                    $this->card('users_by_status', $usersByStatus),
                    $this->card('registrations_last_30_days', $registrations),
                    $this->card('active_organizations', $activeOrganizations),
                    $this->card('pending_account_type_requests', $pendingAccountTypeRequests),
                    $this->card('pending_region_change_requests', $pendingRegionChanges),
                    $this->card('registrations_last_7_days', $registrationsLast7Days),
                ],
                'generated_at' => now()->toIso8601String(),
            ];
        });
    }

    public function organizationStats(User $user, Organization $organization): array
    {
        $permission = 'organization_reports.view';
        $cacheKey = $this->cacheKey($user, $permission, 'organization-stats:'.$organization->uuid);

        return Cache::remember($cacheKey, now()->addMinutes(self::CACHE_TTL_MINUTES), function () use ($user, $organization, $permission): array {
            $now = now();
            $periodStart = $now->copy()->subDays(30);

            $members = ScopeGuard::visibleTo(
                OrganizationMembership::query()->where('organization_id', $organization->getKey()),
                $user,
                $permission,
            );

            $membersByType = $this->groupedCounts(clone $members, 'membership_type');
            $membersByStatus = $this->groupedCounts(clone $members, 'status');
            $joinedLast30Days = (clone $members)
                ->whereBetween('joined_at', [$periodStart, $now])
                ->count();

            $pendingInvitations = $this->visibleQuery(
                OrganizationInvitation::query()->where('organization_id', $organization->getKey()),
                $user,
                $permission,
            )->where('status', 'pending')->where('expires_at', '>', now())->count();

            return [
                'cards' => [
                    $this->card('members_by_type', $membersByType),
                    $this->card('members_by_status', $membersByStatus),
                    $this->card('members_joined_last_30_days', $joinedLast30Days),
                    $this->card('pending_invitations', $pendingInvitations),
                ],
                'generated_at' => now()->toIso8601String(),
            ];
        });
    }

    private function groupedCounts(Builder $query, string $column): array
    {
        return $query
            ->select($column)
            ->selectRaw('COUNT(*) as aggregate')
            ->groupBy($column)
            ->orderBy($column)
            ->pluck('aggregate', $column)
            ->map(fn ($count) => (int) $count)
            ->all();
    }

    private function visibleQuery($query, User $user, string $permission): Builder
    {
        return ScopeGuard::visibleTo($query, $user, $permission);
    }

    private function card(string $key, int|array $value): array
    {
        return [
            'key' => $key,
            'value' => $value,
            'label' => __('dashboard.'.$key),
        ];
    }

    private function cacheKey(User $user, string $permission, string $resource): string
    {
        $access = $user->effectiveAccess();
        $scopeIds = array_map(
            static fn ($scope): int => (int) $scope->getKey(),
            $access->scopesFor($permission),
        );
        sort($scopeIds);

        $identity = [
            'user_id' => (int) $user->getKey(),
            'permission' => $permission,
            'scopes' => $scopeIds,
            'active_scope_id' => (int) $access->activeScope->getKey(),
            'context_id' => $access->activeContextId,
            'locale' => app()->getLocale(),
            'resource' => $resource,
        ];

        return 'admin07:'.hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));
    }
}
