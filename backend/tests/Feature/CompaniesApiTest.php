<?php

namespace Tests\Feature;

use App\Enums\RecordStatus;
use App\Enums\UserRole;
use App\Models\Company;
use App\Models\CompanyReceiver;
use App\Models\Delivery;
use App\Models\HistoryEvent;
use App\Models\Image;
use App\Models\Record;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CompaniesApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_company_endpoints_require_authentication(): void
    {
        $company = Company::factory()->create();

        $this->getJson('/api/companies')->assertUnauthorized();
        $this->getJson('/api/companies/'.$company->id)->assertUnauthorized();
        $this->postJson('/api/companies', ['name' => 'New Company'])->assertUnauthorized();
    }

    public function test_editors_and_viewers_can_list_and_view_companies(): void
    {
        $company = Company::factory()->create(['name' => 'Acme']);

        foreach ([UserRole::EDITOR, UserRole::VIEWER] as $role) {
            $user = User::factory()->create(['role' => $role]);

            $this->actingAs($user, 'web')
                ->getJson('/api/companies')
                ->assertOk()
                ->assertJsonPath('data.0.id', $company->id)
                ->assertJsonPath('data.0.name', 'Acme')
                ->assertJsonPath('data.0.created_at', $company->created_at->toISOString());

            $this->actingAs($user, 'web')
                ->getJson('/api/companies/'.$company->id)
                ->assertOk()
                ->assertExactJson(['data' => [
                    'id' => $company->id,
                    'name' => 'Acme',
                    'created_at' => $company->created_at->toISOString(),
                ]]);
        }
    }

    public function test_list_returns_paginated_companies_with_confirmed_record_counts(): void
    {
        $first = Company::factory()->create(['name' => 'Alpha']);
        $second = Company::factory()->create(['name' => 'Beta']);
        $third = Company::factory()->create(['name' => 'Gamma']);

        Record::factory()->for($first)->count(2)->create(['status' => RecordStatus::CONFIRMED]);
        Record::factory()->for($first)->create(['status' => RecordStatus::NEEDS_REVIEW]);
        Record::factory()->for($second)->create(['status' => RecordStatus::ERROR]);

        $response = $this->actingAs(User::factory()->create(), 'web')
            ->getJson('/api/companies?per_page=2');

        $response->assertOk()
            ->assertJsonPath('data.0.id', $first->id)
            ->assertJsonPath('data.0.records_count', 2)
            ->assertJsonPath('data.1.id', $second->id)
            ->assertJsonPath('data.1.records_count', 0)
            ->assertJsonPath('data.0.created_at', $first->created_at->toISOString())
            ->assertJsonPath('data.1.created_at', $second->created_at->toISOString())
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('links.next', fn ($value) => is_string($value));

        $this->assertSame('Gamma', $third->fresh()->name);
    }

    public function test_list_search_is_case_insensitive_and_matches_substrings(): void
    {
        $match = Company::factory()->create(['name' => 'Northwind Trading']);
        Company::factory()->create(['name' => 'Southwind Trading']);

        $this->actingAs(User::factory()->create(), 'web')
            ->getJson('/api/companies?search=%20NORTHWIND%20')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $match->id)
            ->assertJsonPath('meta.total', 1);
    }

    public function test_invalid_search_and_pagination_parameters_return_validation_errors(): void
    {
        $user = User::factory()->create();

        foreach ([
            '/api/companies?page=0',
            '/api/companies?page=not-a-number',
            '/api/companies?per_page=0',
            '/api/companies?per_page=101',
            '/api/companies?search='.str_repeat('a', 256),
        ] as $url) {
            $this->actingAs($user, 'web')
                ->getJson($url)
                ->assertUnprocessable();
        }
    }

    public function test_show_returns_not_found_for_unknown_company(): void
    {
        $this->actingAs(User::factory()->create(), 'web')
            ->getJson('/api/companies/999999')
            ->assertNotFound();
    }

    public function test_editor_can_create_company_and_name_is_trimmed(): void
    {
        $response = $this->actingAs(User::factory()->create(['role' => UserRole::EDITOR]), 'web')
            ->postJson('/api/companies', ['name' => '  Northwind  ']);

        $response->assertCreated()
            ->assertJsonStructure(['data' => ['id', 'name', 'created_at']])
            ->assertJsonPath('data.name', 'Northwind')
            ->assertJsonMissingPath('data.records_count');

        $company = Company::query()->where('name', 'Northwind')->firstOrFail();

        $response->assertJsonPath('data.created_at', $company->created_at->toISOString());
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z$/',
            $response->json('data.created_at'),
        );
    }

    public function test_viewer_cannot_create_company(): void
    {
        $this->actingAs(User::factory()->create(['role' => UserRole::VIEWER]), 'web')
            ->postJson('/api/companies', ['name' => 'Northwind'])
            ->assertForbidden();
    }

    public function test_company_creation_validates_required_and_maximum_name_length(): void
    {
        $editor = User::factory()->create(['role' => UserRole::EDITOR]);

        $this->actingAs($editor, 'web')
            ->postJson('/api/companies', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name']);

        $this->actingAs($editor, 'web')
            ->postJson('/api/companies', ['name' => str_repeat('a', 256)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name']);
    }

    public function test_company_creation_rejects_names_that_duplicate_after_trim_and_case_folding(): void
    {
        Company::factory()->create(['name' => 'Northwind']);

        $this->actingAs(User::factory()->create(['role' => UserRole::EDITOR]), 'web')
            ->postJson('/api/companies', ['name' => '  NORTHWIND  '])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name'])
            // The frontend translates this exact message (SPEC 23); keep them in sync.
            ->assertJsonPath('errors.name.0', 'A company with this name already exists.');
    }

    public function test_database_rejects_duplicate_normalized_company_names(): void
    {
        Company::factory()->create(['name' => 'Northwind']);

        $this->expectException(QueryException::class);

        Company::factory()->create(['name' => '  NORTHWIND  ']);
    }

    public function test_company_can_be_associated_with_a_record(): void
    {
        $company = Company::factory()->create();
        $record = Record::factory()->for($company)->create();

        $this->assertTrue($record->fresh()->company->is($company));
        $this->assertTrue($company->fresh()->records->first()->is($record));
    }

    public function test_editor_can_rename_company(): void
    {
        $company = Company::factory()->create(['name' => 'Acme']);
        $editor = User::factory()->create(['role' => UserRole::EDITOR]);

        $this->actingAs($editor, 'web')
            ->putJson('/api/companies/'.$company->id, ['name' => '  Acme S.A.  '])
            ->assertOk()
            ->assertJsonPath('data.id', $company->id)
            ->assertJsonPath('data.name', 'Acme S.A.')
            ->assertJsonPath('data.created_at', $company->created_at->toISOString());

        $this->assertDatabaseHas('companies', ['id' => $company->id, 'name' => 'Acme S.A.']);
    }

    public function test_viewer_cannot_rename_company(): void
    {
        $company = Company::factory()->create(['name' => 'Acme']);
        $viewer = User::factory()->create(['role' => UserRole::VIEWER]);

        $this->actingAs($viewer, 'web')
            ->putJson('/api/companies/'.$company->id, ['name' => 'Other'])
            ->assertForbidden();

        $this->assertDatabaseHas('companies', ['id' => $company->id, 'name' => 'Acme']);
    }

    public function test_rename_rejects_name_used_by_another_company_regardless_of_case_or_spaces(): void
    {
        $company = Company::factory()->create(['name' => 'Acme']);
        Company::factory()->create(['name' => 'Beta']);
        $editor = User::factory()->create(['role' => UserRole::EDITOR]);

        $this->actingAs($editor, 'web')
            ->putJson('/api/companies/'.$company->id, ['name' => '  beta '])
            ->assertUnprocessable()
            ->assertJsonPath('errors.name.0', 'A company with this name already exists.');

        $this->assertDatabaseHas('companies', ['id' => $company->id, 'name' => 'Acme']);
    }

    public function test_rename_allows_changing_only_case_or_spacing_of_the_same_company(): void
    {
        $company = Company::factory()->create(['name' => 'acme']);
        $editor = User::factory()->create(['role' => UserRole::EDITOR]);

        $this->actingAs($editor, 'web')
            ->putJson('/api/companies/'.$company->id, ['name' => 'Acme'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Acme');

        $this->assertDatabaseHas('companies', ['id' => $company->id, 'name' => 'Acme']);
    }

    public function test_rename_with_unchanged_name_returns_ok(): void
    {
        $company = Company::factory()->create(['name' => 'Acme']);
        $editor = User::factory()->create(['role' => UserRole::EDITOR]);

        $this->actingAs($editor, 'web')
            ->putJson('/api/companies/'.$company->id, ['name' => 'Acme'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Acme');
    }

    public function test_rename_validates_required_and_maximum_name_length(): void
    {
        $company = Company::factory()->create(['name' => 'Acme']);
        $editor = User::factory()->create(['role' => UserRole::EDITOR]);

        $this->actingAs($editor, 'web')
            ->putJson('/api/companies/'.$company->id, ['name' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name']);

        $this->actingAs($editor, 'web')
            ->putJson('/api/companies/'.$company->id, ['name' => str_repeat('a', 256)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name']);
    }

    public function test_rename_returns_not_found_for_unknown_company_and_unauthorized_without_session(): void
    {
        $company = Company::factory()->create(['name' => 'Acme']);
        $editor = User::factory()->create(['role' => UserRole::EDITOR]);

        $this->putJson('/api/companies/'.$company->id, ['name' => 'Other'])->assertUnauthorized();

        $this->actingAs($editor, 'web')
            ->putJson('/api/companies/999999', ['name' => 'Other'])
            ->assertNotFound();
    }

    public function test_deletion_impact_counts_records_by_status_deliveries_images_and_history_events(): void
    {
        $company = Company::factory()->create(['name' => 'Acme']);
        $other = Company::factory()->create(['name' => 'Beta']);
        $editor = User::factory()->create(['role' => UserRole::EDITOR]);

        $confirmed = Record::factory()->for($company)->create(['status' => RecordStatus::CONFIRMED]);
        Record::factory()->for($company)->create(['status' => RecordStatus::CONFIRMED]);
        $review = Record::factory()->for($company)->create(['status' => RecordStatus::NEEDS_REVIEW]);
        Record::factory()->for($company)->create(['status' => RecordStatus::ERROR]);
        Record::factory()->for($other)->create(['status' => RecordStatus::CONFIRMED]);

        Delivery::factory()->for($confirmed)->create();
        Image::factory()->for($review, 'record')->create();
        Image::factory()->for($confirmed, 'record')->create();
        HistoryEvent::factory()->for($confirmed, 'record')->count(3)->create();
        HistoryEvent::factory()->for($review, 'record')->create();

        $this->actingAs($editor, 'web')
            ->getJson('/api/companies/'.$company->id.'/deletion-impact')
            ->assertOk()
            ->assertExactJson(['data' => [
                'company' => ['id' => $company->id, 'name' => 'Acme'],
                'records_total' => 4,
                'records_by_status' => ['CONFIRMED' => 2, 'NEEDS_REVIEW' => 1, 'ERROR' => 1],
                'deliveries_count' => 1,
                'images_count' => 2,
                'history_events_count' => 4,
                'receivers_count' => 0,
            ]]);
    }

    public function test_deletion_impact_counts_the_company_receivers(): void
    {
        $company = Company::factory()->create(['name' => 'Acme']);
        CompanyReceiver::factory()->count(2)->for($company)->create();
        CompanyReceiver::factory()->create();
        $editor = User::factory()->create(['role' => UserRole::EDITOR]);

        $this->actingAs($editor, 'web')
            ->getJson('/api/companies/'.$company->id.'/deletion-impact')
            ->assertOk()
            ->assertJsonPath('data.receivers_count', 2);
    }

    public function test_deletion_impact_returns_zeros_and_empty_status_object_for_company_without_records(): void
    {
        $company = Company::factory()->create(['name' => 'Empty']);
        $editor = User::factory()->create(['role' => UserRole::EDITOR]);

        $this->actingAs($editor, 'web')
            ->getJson('/api/companies/'.$company->id.'/deletion-impact')
            ->assertOk()
            ->assertExactJson(['data' => [
                'company' => ['id' => $company->id, 'name' => 'Empty'],
                'records_total' => 0,
                'records_by_status' => [],
                'deliveries_count' => 0,
                'images_count' => 0,
                'history_events_count' => 0,
                'receivers_count' => 0,
            ]]);
    }

    public function test_deletion_impact_is_forbidden_for_viewers_and_not_found_for_unknown_company(): void
    {
        $company = Company::factory()->create(['name' => 'Acme']);
        $viewer = User::factory()->create(['role' => UserRole::VIEWER]);
        $editor = User::factory()->create(['role' => UserRole::EDITOR]);

        $this->actingAs($viewer, 'web')
            ->getJson('/api/companies/'.$company->id.'/deletion-impact')
            ->assertForbidden();

        $this->actingAs($editor, 'web')
            ->getJson('/api/companies/999999/deletion-impact')
            ->assertNotFound();
    }

    public function test_deletion_impact_requires_authentication(): void
    {
        $company = Company::factory()->create(['name' => 'Acme']);

        $this->getJson('/api/companies/'.$company->id.'/deletion-impact')->assertUnauthorized();
    }
}
