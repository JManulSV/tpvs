<?php

namespace App\Http\Requests\Companies;

use App\Models\Company;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreCompanyRequest extends FormRequest
{
    use ValidatesCompanyName;

    public function authorize(): bool
    {
        return $this->user()?->can('create', Company::class) ?? false;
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
            $this->validateCompanyNameIsUnique($validator);
        }];
    }
}
