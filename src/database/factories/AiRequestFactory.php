<?php

namespace Database\Factories;

use App\Enums\AiRequestStatus;
use App\Models\AiRequest;
use App\Models\Kari;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AiRequest>
 */
class AiRequestFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'kari_id' => Kari::factory(),
            'question_id' => null,
            'requested_by' => User::factory(),
            'status' => AiRequestStatus::Candidate,
            'provider' => 'fake',
            'model' => 'fake',
            'prompt_version' => 'v1',
            'input_hash' => hash('sha256', fake()->uuid()),
            'input_tokens' => 100,
            'output_tokens' => 50,
            'response' => [],
        ];
    }
}
