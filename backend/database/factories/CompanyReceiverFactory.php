<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\CompanyReceiver;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CompanyReceiver>
 */
class CompanyReceiverFactory extends Factory
{
    protected $model = CompanyReceiver::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'name' => fake()->unique()->name(),
            'is_default' => false,
        ];
    }
}
