<?php

namespace Database\Factories;

use App\Enums\ImportStatus;
use App\Models\Import;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Import>
 */
class ImportFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'imported_by' => User::factory(),
            'source_type' => 'git',
            'source' => 'https://github.com/example/app',
            'commit_sha' => fake()->sha1(),
            'manifest_sha256' => hash('sha256', fake()->uuid()),
            'status' => ImportStatus::Succeeded,
            'warnings' => [],
            'error_message' => null,
        ];
    }
}
