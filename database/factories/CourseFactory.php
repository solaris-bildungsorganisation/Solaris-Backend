<?php

namespace Database\Factories;

use App\Models\Course;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Course>
 */
class CourseFactory extends Factory
{
    protected $model = Course::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->sentence(3),
            'description' => [
                'ar' => 'وصف تجريبي للدورة التدريبية باللغة العربية',
                'en' => 'Sample course description in English',
                'de' => 'Beispielbeschreibung für einen Kurs auf Deutsch',
            ],
            'language' => 'ar',
            'type' => 'academic',
            'delivery_mode' => 'self_paced',
            'level' => null,
            'duration_hours' => 10,
            'starts_at' => now(),
            'ends_at' => null,
            'organization_id' => null,
            'status' => 'draft',
            'created_by' => User::factory(),
        ];
    }
}
