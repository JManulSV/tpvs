<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Company;
use App\Models\CompanyReceiver;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CompanyReceiversApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_receivers_endpoint_requires_authentication(): void
    {
        $company = Company::factory()->create();

        $this->getJson('/api/companies/'.$company->id.'/receivers')->assertUnauthorized();
    }

    public function test_index_returns_only_the_company_receivers_ordered_by_name(): void
    {
        $company = Company::factory()->create();
        $other = Company::factory()->create();

        CompanyReceiver::factory()->for($company)->create(['name' => 'Luis Pérez', 'is_default' => false]);
        CompanyReceiver::factory()->for($company)->create(['name' => 'Ana López', 'is_default' => true]);
        CompanyReceiver::factory()->for($other)->create(['name' => 'Otra Persona']);

        $this->actingAs(User::factory()->create(['role' => UserRole::EDITOR]), 'web')
            ->getJson('/api/companies/'.$company->id.'/receivers')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.name', 'Ana López')
            ->assertJsonPath('data.0.is_default', true)
            ->assertJsonPath('data.0.company_id', $company->id)
            ->assertJsonPath('data.1.name', 'Luis Pérez')
            ->assertJsonPath('data.1.is_default', false)
            ->assertJsonStructure(['data' => [['id', 'company_id', 'name', 'is_default', 'created_at']]]);
    }

    public function test_editors_and_viewers_can_list_receivers(): void
    {
        $company = Company::factory()->create();
        $receiver = CompanyReceiver::factory()->for($company)->create(['name' => 'Ana López']);

        foreach ([UserRole::EDITOR, UserRole::VIEWER] as $role) {
            $user = User::factory()->create(['role' => $role]);

            $this->actingAs($user, 'web')
                ->getJson('/api/companies/'.$company->id.'/receivers')
                ->assertOk()
                ->assertJsonPath('data.0.id', $receiver->id);
        }
    }

    public function test_index_returns_an_empty_list_for_a_company_without_receivers(): void
    {
        $company = Company::factory()->create();

        $this->actingAs(User::factory()->create(['role' => UserRole::VIEWER]), 'web')
            ->getJson('/api/companies/'.$company->id.'/receivers')
            ->assertOk()
            ->assertExactJson(['data' => []]);
    }

    public function test_index_returns_not_found_for_an_unknown_company(): void
    {
        $this->actingAs(User::factory()->create(['role' => UserRole::EDITOR]), 'web')
            ->getJson('/api/companies/999999/receivers')
            ->assertNotFound();
    }
}
