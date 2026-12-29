<?php

namespace Database\Factories;

use App\Models\Project;
use App\Models\User;
use App\Support\AnswerLink;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Project>
 */
class ProjectFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $link = AnswerLink::issue();

        return [
            'name' => fake()->words(3, true),
            'description' => fake()->sentence(),
            'repository_url' => 'https://github.com/example/'.fake()->unique()->slug(2),
            'created_by' => User::factory(),
            'answer_token' => $link->token,
            'answer_token_hash' => $link->hash,
        ];
    }
}
