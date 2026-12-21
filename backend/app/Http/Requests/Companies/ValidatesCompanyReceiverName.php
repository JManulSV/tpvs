<?php

namespace App\Http\Requests\Companies;

use App\Models\CompanyReceiver;
use Illuminate\Validation\Validator;

trait ValidatesCompanyReceiverName
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('name'))) {
            $this->merge(['name' => trim($this->input('name'))]);
        }
    }

    /**
     * @return array<string, array<int, string>>
     */
    protected function receiverNameRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'is_default' => ['sometimes', 'boolean'],
        ];
    }

    protected function validateReceiverNameIsUnique(Validator $validator, int $companyId, ?int $ignoreReceiverId = null): void
    {
        $name = $this->input('name');

        if (! is_string($name) || $name === '') {
            return;
        }

        $exists = CompanyReceiver::query()
            ->where('company_id', $companyId)
            ->when($ignoreReceiverId !== null, static fn ($query) => $query->whereKeyNot($ignoreReceiverId))
            ->whereRaw('LOWER(BTRIM(name)) = LOWER(BTRIM(?))', [$name])
            ->exists();

        if ($exists) {
            $validator->errors()->add('name', 'A receiver with this name already exists for this company.');
        }
    }
}
