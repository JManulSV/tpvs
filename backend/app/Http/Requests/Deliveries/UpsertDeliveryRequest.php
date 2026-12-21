<?php

namespace App\Http\Requests\Deliveries;

use App\Domain\Deliveries\DeliveryInputNormalizer;
use App\Models\CompanyReceiver;
use App\Models\Delivery;
use App\Models\Record;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

class UpsertDeliveryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('prepareDelivery', $this->route('record')) ?? false;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('delivered_by_name'))) {
            $this->merge(['delivered_by_name' => trim($this->input('delivered_by_name'))]);
        }

        if (is_string($this->input('received_by_name'))) {
            $receivedByName = trim($this->input('received_by_name'));

            $this->merge(['received_by_name' => $receivedByName === '' ? null : $receivedByName]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'delivery_date' => ['required', 'date'],
            'delivered_by_name' => ['required', 'string', 'max:255'],
            'received_by_name' => ['sometimes', 'nullable', 'string', 'max:255', $this->receivedByNameMustBeKnown()],
            'requested_cash_amount' => ['required', 'string', 'regex:/^\d{1,10}(?:\.\d{1,2})?$/'],
            'cash_commission_percentage' => ['required', 'string', 'regex:/^\d{1,3}(?:\.\d{1,2})?$/', 'numeric', 'between:0,100'],
            'denominations' => ['present', 'array'],
            'denominations.*' => ['required', 'array'],
            'denominations.*.value' => ['required', 'string', 'regex:/^\d{1,4}(?:\.\d{1,2})?$/'],
            'denominations.*.quantity' => ['required', 'integer', 'min:0'],
            'prepared_return_amount' => ['prohibited'],
            'transfer_amount' => ['prohibited'],
            'cash_commission' => ['prohibited'],
            'cash_amount' => ['prohibited'],
            'record_id' => ['prohibited'],
            'status' => ['prohibited'],
            'source' => ['prohibited'],
            'reason' => ['prohibited'],
            'total' => ['prohibited'],
            'cash_total' => ['prohibited'],
        ];
    }

    /**
     * The saved value on a prepared delivery is kept even if it is no longer in the catalog
     * (SPEC 41). Anything else must be a receiver of the record's company.
     */
    public function validated($key = null, $default = null): mixed
    {
        $validated = parent::validated($key, $default);

        if ($key !== null || ! is_array($validated) || ($validated['received_by_name'] ?? null) === null) {
            return $validated;
        }

        if ($validated['received_by_name'] === $this->savedReceivedByName()) {
            return $validated;
        }

        // Store the spelling of the catalog, not the typed one.
        $validated['received_by_name'] = $this->catalogReceiverName($validated['received_by_name'])
            ?? $validated['received_by_name'];

        return $validated;
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $denominations = $this->input('denominations', []);
                if (! is_array($denominations)) {
                    return;
                }

                $normalizer = app(DeliveryInputNormalizer::class);
                $seen = [];

                foreach ($denominations as $index => $denomination) {
                    $quantity = (int) ($denomination['quantity'] ?? 0);

                    if ($quantity === 0) {
                        continue;
                    }

                    $value = $normalizer->canonicalDenomination((string) ($denomination['value'] ?? ''));

                    if ($value === null) {
                        $validator->errors()->add(
                            "denominations.{$index}.value",
                            'The denomination is not part of the official list.',
                        );

                        continue;
                    }

                    if (isset($seen[$value])) {
                        $validator->errors()->add(
                            "denominations.{$index}.value",
                            'The denomination is duplicated.',
                        );

                        continue;
                    }

                    $seen[$value] = true;
                }
            },
        ];
    }

    private function receivedByNameMustBeKnown(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if ($value === null || $value === $this->savedReceivedByName()) {
                return;
            }

            if ($this->catalogReceiverName($value) === null) {
                $fail("The receiver must be one of the company's receivers.");
            }
        };
    }

    private function savedReceivedByName(): ?string
    {
        $record = $this->route('record');

        if (! $record instanceof Record) {
            return null;
        }

        return Delivery::query()
            ->where('record_id', $record->getKey())
            ->value('received_by_name');
    }

    private function catalogReceiverName(string $name): ?string
    {
        $record = $this->route('record');

        if (! $record instanceof Record || $record->company_id === null) {
            return null;
        }

        return CompanyReceiver::query()
            ->where('company_id', $record->company_id)
            ->whereRaw('LOWER(BTRIM(name)) = LOWER(BTRIM(?))', [$name])
            ->value('name');
    }
}
