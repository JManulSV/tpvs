<?php

namespace App\Http\Resources;

use App\Models\HistoryEvent;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One human action on a record or its delivery, with its field changes (SPEC 31).
 *
 * @mixin HistoryEvent
 */
class HistoryEventResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->getKey(),
            'action' => $this->action->value,
            'reason' => $this->reason,
            'created_at' => $this->created_at?->toISOString(),
            'delivery_id' => $this->delivery_id,
            'user' => $this->whenLoaded('user', static fn (User $user): array => [
                'id' => $user->getKey(),
                'name' => $user->name,
                'email' => $user->email,
            ]),
            'changes' => HistoryChangeResource::collection($this->whenLoaded('changes')),
        ];
    }
}
