<?php

namespace App\Http\Resources;

use App\Models\CompanyReceiver;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CompanyReceiver */
class CompanyReceiverResource extends JsonResource
{
    /**
     * @return array{id: int, company_id: int, name: string, is_default: bool, created_at: string|null}
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->getKey(),
            'company_id' => $this->company_id,
            'name' => $this->name,
            'is_default' => $this->is_default,
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
