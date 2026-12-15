<?php

namespace App\Http\Requests\Companies;

use App\Models\Company;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateCompanyRequest extends FormRequest
{
    use ValidatesCompanyName;

    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('company')) ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return $this->companyNameRules();
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            $company = $this->route('company');

            $this->validateCompanyNameIsUnique(
                $validator,
                $company instanceof Company ? $company->getKey() : null,
            );
        }];
    }
}
