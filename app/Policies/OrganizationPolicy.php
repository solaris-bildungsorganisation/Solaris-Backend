<?php

namespace App\Policies;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class OrganizationPolicy
{
    public function viewAny(User $user): Response
    {
        return ScopeGuard::authorize(
            $user,
            'organizations.view_any',
        );
    }

    public function view(User $user, Organization $organization): Response
    {
        return ScopeGuard::authorize(
            $user,
            'organizations.view',
            $organization,
            'organizations.view_any',
        );
    }

    public function create(User $user): Response
    {
        return ScopeGuard::authorize(
            $user,
            'organizations.create',
        );
    }

    public function update(User $user, Organization $organization): Response
    {
        if ($organization->status === 'archived') {
            return Response::deny('لا يمكن تعديل مؤسسة مؤرشفة.');
        }

        return ScopeGuard::authorize(
            $user,
            'organizations.update',
            $organization,
            'organizations.view',
        );
    }

    public function updateStatus(User $user, Organization $organization): Response
    {
        return ScopeGuard::authorize(
            $user,
            'organizations.update_status',
            $organization,
            'organizations.view',
        );
    }

    public function verify(User $user, Organization $organization): Response
    {
        return ScopeGuard::authorize(
            $user,
            'organizations.verify',
            $organization,
            'organizations.view',
        );
    }
}
