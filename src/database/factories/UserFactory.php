<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $login = fake()->unique()->userName();

        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'github_id' => fake()->unique()->numberBetween(1, 999_999_999),
            'github_login' => $login,
            'github_token' => null,
            'remember_token' => Str::random(10),
        ];
    }

    /**
     * 確かめ済みのメールがない GitHub アカウント
     */
    public function withoutEmail(): static
    {
        return $this->state(fn () => ['email' => null]);
    }
}
