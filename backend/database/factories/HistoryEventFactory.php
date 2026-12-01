<?php

namespace Database\Factories;

use App\Enums\HistoryAction;
use App\Models\HistoryEvent;
use App\Models\Record;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<HistoryEvent>
 */
class HistoryEventFactory extends Factory
{
    protected $model = HistoryEvent::class;

    public function definition(): array
    {
        return [
            'record_id' => Record::factory(),
            'delivery_id' => null,
            'user_id' => User::factory(),
            'action' => HistoryAction::RECORD_REVIEWED,
            'reason' => 'Factory test change',
        ];
    }
}
