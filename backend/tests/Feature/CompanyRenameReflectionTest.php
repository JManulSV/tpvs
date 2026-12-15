<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Company;
use App\Models\HistoryChange;
use App\Models\HistoryEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Support\Concerns\CreatesConfirmedRecords;
use Tests\TestCase;

/**
 * SPEC 35: a rename is a correction. Current views show the new name, while the history of a
 * record keeps the name that was stored when each change happened.
 */
class CompanyRenameReflectionTest extends TestCase
{
    use CreatesConfirmedRecords, RefreshDatabase;

    public function test_renamed_company_shows_its_new_name_in_records_and_reports_but_history_keeps_the_old_name(): void
    {
        $company = Company::factory()->create(['name' => 'Acme']);
        $record = $this->record($company, [
            'week' => 38,
            'week_start_date' => '2026-09-07',
            'week_end_date' => '2026-09-13',
            'commission_percentage' => '2.00',
        ], ['10000.00']);

        $editor = User::factory()->create(['role' => UserRole::EDITOR]);

        // The history of the record was written while the company was still "Acme".
        $event = HistoryEvent::factory()->for($record, 'record')->create(['user_id' => $editor->getKey()]);
        HistoryChange::factory()->create([
            'history_event_id' => $event->getKey(),
            'field_name' => 'company',
            'previous_value' => null,
            'new_value' => 'Acme',
        ]);

        $this->actingAs($editor, 'web')
            ->putJson('/api/companies/'.$company->getKey(), ['name' => 'Acme S.A.'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Acme S.A.');

        $this->actingAs($editor, 'web')
            ->getJson('/api/records?company_id='.$company->getKey())
            ->assertOk()
            ->assertJsonFragment(['name' => 'Acme S.A.'])
            ->assertJsonMissing(['name' => 'Acme']);

        $this->actingAs($editor, 'web')
            ->getJson('/api/reports?year=2026&month=9&week=38&company_id='.$company->getKey())
            ->assertOk()
            ->assertJsonPath('data.companies.0.company.name', 'Acme S.A.');

        $this->actingAs($editor, 'web')
            ->getJson('/api/records/'.$record->getKey().'/history')
            ->assertOk()
            ->assertJsonFragment(['field_name' => 'company', 'new_value' => 'Acme'])
            ->assertJsonMissing(['new_value' => 'Acme S.A.']);
    }

    public function test_the_excel_export_shows_the_new_company_name_and_not_the_old_one(): void
    {
        $company = Company::factory()->create(['name' => 'Acme']);
        $this->record($company, [
            'week' => 38,
            'week_start_date' => '2026-09-07',
            'week_end_date' => '2026-09-13',
            'commission_percentage' => '2.00',
        ], ['10000.00']);

        $editor = User::factory()->create(['role' => UserRole::EDITOR]);

        $this->actingAs($editor, 'web')
            ->putJson('/api/companies/'.$company->getKey(), ['name' => 'Acme S.A.'])
            ->assertOk();

        $values = $this->cellValues($this->actingAs($editor, 'web')
            ->get('/api/documents/excel?year=2026&month=9'));

        $this->assertContains('Acme S.A.', $values);
        $this->assertNotContains('Acme', $values);
    }

    /** @return list<mixed> */
    private function cellValues(TestResponse $response): array
    {
        $path = tempnam(sys_get_temp_dir(), 'test-xlsx-');
        file_put_contents($path, $response->streamedContent());

        try {
            $spreadsheet = IOFactory::load($path);
        } finally {
            @unlink($path);
        }

        return array_merge(...array_map(
            static fn (array $row): array => array_values($row),
            $spreadsheet->getActiveSheet()->toArray(),
        ));
    }
}
