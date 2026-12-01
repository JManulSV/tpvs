<?php

namespace App\Http\Resources;

use App\Models\HistoryChange;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One field change inside a history event. Its id is not exposed (SPEC 31).
 *
 * @mixin HistoryChange
 */
class HistoryChangeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'field_name' => $this->field_name,
            'previous_value' => $this->previous_value,
            'new_value' => $this->new_value,
        ];
    }
}
