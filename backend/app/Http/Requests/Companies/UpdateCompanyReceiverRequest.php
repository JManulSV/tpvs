<?php

namespace App\Http\Requests\Companies;

use App\Models\Company;
use App\Models\CompanyReceiver;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateCompanyReceiverRequest extends FormRequest
{
    use ValidatesCompanyReceiverName;

    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('receiver')) ?? false;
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
            $receiver = $this->route('receiver');

            if ($company instanceof Company && $receiver instanceof CompanyReceiver) {
                $this->validateReceiverNameIsUnique($validator, $company->getKey(), $receiver->getKey());
            }
        }];
    }
}
