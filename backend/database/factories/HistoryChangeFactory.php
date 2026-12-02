<?php

namespace Database\Factories;

use App\Models\HistoryChange;
use App\Models\HistoryEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<HistoryChange>
 */
class HistoryChangeFactory extends Factory
{
    protected $model = HistoryChange::class;

    public function definition(): array
    {
        return [
            'history_event_id' => HistoryEvent::factory(),
            'field_name' => 'status',
            'previous_value' => 'PENDING',
            'new_value' => 'NEEDS_REVIEW',
        ];
    }
}
