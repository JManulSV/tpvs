<?php

namespace App\Http\Requests\Companies;

use App\Models\Company;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class DeleteCompanyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('delete', $this->route('company')) ?? false;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('confirm_name'))) {
            $this->merge(['confirm_name' => trim($this->input('confirm_name'))]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'confirm_name' => ['required', 'string', 'max:255'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            $company = $this->route('company');
            $confirmation = $this->input('confirm_name');

            if (! $company instanceof Company || ! is_string($confirmation)) {
                return;
            }

            if ($confirmation !== $company->name) {
                $validator->errors()->add(
                    'confirm_name',
                    'The confirmation name does not match the company name.',
                );
            }
        }];
    }
}
