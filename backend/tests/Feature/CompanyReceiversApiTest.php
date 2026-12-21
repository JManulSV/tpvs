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

    public function test_write_endpoints_require_authentication(): void
    {
        $receiver = CompanyReceiver::factory()->create();
        $base = '/api/companies/'.$receiver->company_id.'/receivers';

        $this->postJson($base, ['name' => 'Ana'])->assertUnauthorized();
        $this->putJson($base.'/'.$receiver->id, ['name' => 'Ana'])->assertUnauthorized();
        $this->deleteJson($base.'/'.$receiver->id)->assertUnauthorized();
    }

    public function test_editor_creates_a_receiver(): void
    {
        $company = Company::factory()->create();

        $this->actingAs(User::factory()->create(['role' => UserRole::EDITOR]), 'web')
            ->postJson('/api/companies/'.$company->id.'/receivers', ['name' => '  Ana López  '])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Ana López')
            ->assertJsonPath('data.company_id', $company->id)
            ->assertJsonPath('data.is_default', false);

        $this->assertDatabaseHas('company_receivers', ['company_id' => $company->id, 'name' => 'Ana López']);
    }

    public function test_creating_with_is_default_marks_it_and_unmarks_the_previous_default(): void
    {
        $company = Company::factory()->create();
        $previous = CompanyReceiver::factory()->for($company)->create(['name' => 'Ana', 'is_default' => true]);

        $this->actingAs(User::factory()->create(['role' => UserRole::EDITOR]), 'web')
            ->postJson('/api/companies/'.$company->id.'/receivers', ['name' => 'Luis', 'is_default' => true])
            ->assertCreated()
            ->assertJsonPath('data.is_default', true);

        $this->assertFalse($previous->fresh()->is_default);
        $this->assertSame(1, CompanyReceiver::query()->where('company_id', $company->id)->where('is_default', true)->count());
    }

    public function test_duplicate_name_in_the_same_company_is_rejected_ignoring_case_and_spaces(): void
    {
        $company = Company::factory()->create();
        CompanyReceiver::factory()->for($company)->create(['name' => 'Ana López']);

        $this->actingAs(User::factory()->create(['role' => UserRole::EDITOR]), 'web')
            ->postJson('/api/companies/'.$company->id.'/receivers', ['name' => '  ana lópez '])
            ->assertUnprocessable()
            ->assertJsonPath('errors.name.0', 'A receiver with this name already exists for this company.');
    }

    public function test_the_same_name_is_valid_in_another_company(): void
    {
        $company = Company::factory()->create();
        $other = Company::factory()->create();
        CompanyReceiver::factory()->for($other)->create(['name' => 'Ana López']);

        $this->actingAs(User::factory()->create(['role' => UserRole::EDITOR]), 'web')
            ->postJson('/api/companies/'.$company->id.'/receivers', ['name' => 'Ana López'])
            ->assertCreated();
    }

    public function test_updating_only_the_case_of_the_same_receiver_is_valid(): void
    {
        $receiver = CompanyReceiver::factory()->create(['name' => 'Ana López']);

        $this->actingAs(User::factory()->create(['role' => UserRole::EDITOR]), 'web')
            ->putJson('/api/companies/'.$receiver->company_id.'/receivers/'.$receiver->id, ['name' => 'ANA LÓPEZ'])
            ->assertOk()
            ->assertJsonPath('data.name', 'ANA LÓPEZ');
    }

    public function test_update_rejects_the_name_of_another_receiver_in_the_same_company(): void
    {
        $company = Company::factory()->create();
        CompanyReceiver::factory()->for($company)->create(['name' => 'Ana']);
        $receiver = CompanyReceiver::factory()->for($company)->create(['name' => 'Luis']);

        $this->actingAs(User::factory()->create(['role' => UserRole::EDITOR]), 'web')
            ->putJson('/api/companies/'.$company->id.'/receivers/'.$receiver->id, ['name' => 'ana'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.name.0', 'A receiver with this name already exists for this company.');
    }

    public function test_marking_a_receiver_as_default_unmarks_the_previous_one(): void
    {
        $company = Company::factory()->create();
        $previous = CompanyReceiver::factory()->for($company)->create(['name' => 'Ana', 'is_default' => true]);
        $receiver = CompanyReceiver::factory()->for($company)->create(['name' => 'Luis']);

        $this->actingAs(User::factory()->create(['role' => UserRole::EDITOR]), 'web')
            ->putJson('/api/companies/'.$company->id.'/receivers/'.$receiver->id, ['name' => 'Luis', 'is_default' => true])
            ->assertOk()
            ->assertJsonPath('data.is_default', true);

        $this->assertFalse($previous->fresh()->is_default);
        $this->assertTrue($receiver->fresh()->is_default);
        $this->assertSame(1, CompanyReceiver::query()->where('company_id', $company->id)->where('is_default', true)->count());
    }

    public function test_update_without_is_default_keeps_the_current_default(): void
    {
        $receiver = CompanyReceiver::factory()->create(['name' => 'Ana', 'is_default' => true]);

        $this->actingAs(User::factory()->create(['role' => UserRole::EDITOR]), 'web')
            ->putJson('/api/companies/'.$receiver->company_id.'/receivers/'.$receiver->id, ['name' => 'Ana María'])
            ->assertOk()
            ->assertJsonPath('data.is_default', true)
            ->assertJsonPath('data.name', 'Ana María');
    }

    public function test_unmarking_the_default_leaves_the_company_without_one(): void
    {
        $receiver = CompanyReceiver::factory()->create(['name' => 'Ana', 'is_default' => true]);

        $this->actingAs(User::factory()->create(['role' => UserRole::EDITOR]), 'web')
            ->putJson('/api/companies/'.$receiver->company_id.'/receivers/'.$receiver->id, ['name' => 'Ana', 'is_default' => false])
            ->assertOk()
            ->assertJsonPath('data.is_default', false);

        $this->assertSame(0, CompanyReceiver::query()->where('company_id', $receiver->company_id)->where('is_default', true)->count());
    }

    public function test_editor_deletes_a_receiver_and_the_default_disappears_with_it(): void
    {
        $company = Company::factory()->create();
        $receiver = CompanyReceiver::factory()->for($company)->create(['is_default' => true]);

        $this->actingAs(User::factory()->create(['role' => UserRole::EDITOR]), 'web')
            ->deleteJson('/api/companies/'.$company->id.'/receivers/'.$receiver->id)
            ->assertNoContent();

        $this->assertDatabaseMissing('company_receivers', ['id' => $receiver->id]);
        $this->assertSame(0, CompanyReceiver::query()->where('company_id', $company->id)->count());
    }

    public function test_a_receiver_from_another_company_is_not_found(): void
    {
        $company = Company::factory()->create();
        $receiver = CompanyReceiver::factory()->create(['name' => 'Ana']);
        $editor = User::factory()->create(['role' => UserRole::EDITOR]);

        $this->actingAs($editor, 'web')
            ->putJson('/api/companies/'.$company->id.'/receivers/'.$receiver->id, ['name' => 'Otro'])
            ->assertNotFound();

        $this->actingAs($editor, 'web')
            ->deleteJson('/api/companies/'.$company->id.'/receivers/'.$receiver->id)
            ->assertNotFound();

        $this->assertDatabaseHas('company_receivers', ['id' => $receiver->id, 'name' => 'Ana']);
    }

    public function test_viewer_cannot_write_receivers(): void
    {
        $receiver = CompanyReceiver::factory()->create(['name' => 'Ana']);
        $base = '/api/companies/'.$receiver->company_id.'/receivers';
        $viewer = User::factory()->create(['role' => UserRole::VIEWER]);

        $this->actingAs($viewer, 'web')->postJson($base, ['name' => 'Luis'])->assertForbidden();
        $this->actingAs($viewer, 'web')->putJson($base.'/'.$receiver->id, ['name' => 'Luis'])->assertForbidden();
        $this->actingAs($viewer, 'web')->deleteJson($base.'/'.$receiver->id)->assertForbidden();

        $this->assertDatabaseHas('company_receivers', ['id' => $receiver->id, 'name' => 'Ana']);
        $this->assertSame(1, CompanyReceiver::query()->count());
    }
}
