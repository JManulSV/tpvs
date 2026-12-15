<?php

namespace App\Http\Requests\Companies;

use App\Models\Company;
use Illuminate\Validation\Validator;

trait ValidatesCompanyName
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
    protected function companyNameRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
        ];
    }

    protected function validateCompanyNameIsUnique(Validator $validator, ?int $ignoreCompanyId = null): void
    {
        $name = $this->input('name');

        if (! is_string($name) || $name === '') {
            return;
        }

        $exists = Company::query()
            ->when($ignoreCompanyId !== null, static fn ($query) => $query->whereKeyNot($ignoreCompanyId))
            ->whereRaw('LOWER(BTRIM(name)) = LOWER(BTRIM(?))', [$name])
            ->exists();

        if ($exists) {
            $validator->errors()->add('name', 'A company with this name already exists.');
        }
    }
}
