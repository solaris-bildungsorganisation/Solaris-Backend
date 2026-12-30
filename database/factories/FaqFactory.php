<?php

namespace Database\Factories;

use App\Models\Faq;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Faq>
 */
class FaqFactory extends Factory
{
    protected $model = Faq::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $question = [
            'ar' => $this->faker->sentence(),
            'en' => $this->faker->sentence(),
            'de' => $this->faker->sentence(),
        ];
        $answer = [
            'ar' => $this->faker->paragraph(),
            'en' => $this->faker->paragraph(),
            'de' => $this->faker->paragraph(),
        ];

        return [
            'question' => $question,
            'answer' => $answer,
            'category' => $this->faker->randomElement(['account', 'courses', 'technical', 'other']),
            'position' => $this->faker->numberBetween(1, 100),
            'is_published' => true,
        ];
    }

    public function unpublished(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_published' => false,
        ]);
    }
}
