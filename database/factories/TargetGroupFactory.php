<?php

namespace Database\Factories;

use App\Models\TargetGroup;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<TargetGroup>
 */
class TargetGroupFactory extends Factory
{
    protected $model = TargetGroup::class;

    public function definition(): array
    {
        $name = fake()->unique()->words(2, true);

        return [
            'name' => [
                'ar' => $name,
                'en' => $name,
                'de' => $name,
            ],
            'slug' => Str::slug($name).'-'.fake()->unique()->numberBetween(1000, 9999),
            'is_active' => true,
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn () => ['is_active' => false]);
    }
}
