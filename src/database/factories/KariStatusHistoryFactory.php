<?php

namespace Database\Factories;

use App\Enums\KariStatus;
use App\Enums\KariStatusCause;
use App\Models\Kari;
use App\Models\KariStatusHistory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<KariStatusHistory>
 */
class KariStatusHistoryFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'kari_id' => Kari::factory(),
            'from_status' => null,
            'to_status' => KariStatus::Unasked,
            'cause' => KariStatusCause::Import,
            'changed_by' => null,
            'import_id' => null,
            'note' => null,
        ];
    }
}
