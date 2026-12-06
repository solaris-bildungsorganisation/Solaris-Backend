<?php

namespace Database\Factories;

use App\Models\AccountTypeRequest;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<AccountTypeRequest> */
class AccountTypeRequestFactory extends Factory
{
    protected $model = AccountTypeRequest::class;

    public function definition(): array
    {
        // يجب تشغيل RbacCatalog seeders قبل استخدام المصنع.
        $role = Role::query()
            ->where('name', 'mentor')
            ->where('guard_name', 'web')
            ->whereNull('scope_id')
            ->firstOrFail();

        return [
            'user_id' => User::factory(),
            'requested_role_id' => $role->getKey(),
            'organization_id' => null,
            'region_id' => null,
            'purpose' => fake()->paragraph(),
            'attachments' => [],
            'status' => 'pending',
        ];
    }

    public function underReview(): static
    {
        return $this->state(fn () => ['status' => 'under_review']);
    }
}
