<?php

namespace App\Http\Requests\Companies;

use App\Models\Company;
use App\Models\CompanyReceiver;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreCompanyReceiverRequest extends FormRequest
{
    use ValidatesCompanyReceiverName;

    public function authorize(): bool
    {
        return $this->user()?->can('create', [CompanyReceiver::class, $this->route('company')]) ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return $this->receiverNameRules();
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            $company = $this->route('company');

            if ($company instanceof Company) {
                $this->validateReceiverNameIsUnique($validator, $company->getKey());
            }
        }];
    }
}
