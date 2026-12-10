<?php

namespace Database\Factories;

use App\Enums\QuestionStatus;
use App\Models\Kari;
use App\Models\Question;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Question>
 */
class QuestionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'kari_id' => Kari::factory(),
            'ai_request_id' => null,
            'ai_body' => null,
            'body' => fake()->sentence().'？',
            'dev_note' => null,
            'status' => QuestionStatus::Draft,
            'created_by' => User::factory(),
            'sent_by' => null,
            'sent_at' => null,
            'answer_token_hash' => null,
            'answer_token_expires_at' => null,
        ];
    }
}
