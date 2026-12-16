<?php

namespace Tests\Feature;

use App\Domain\Records\RecordHistoryService;
use App\Enums\HistoryAction;
use App\Enums\RecordSource;
use App\Enums\RecordStatus;
use App\Models\Company;
use App\Models\Record;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Concerns\AssertsHistoryEvents;
use Tests\TestCase;

class RecordHistoryServiceTest extends TestCase
{
    use AssertsHistoryEvents, RefreshDatabase;

    public function test_snapshot_canonicalizes_record_and_detail_values(): void
    {
        $company = Company::factory()->create(['name' => '  Acme  ']);
        $record = Record::factory()->for($company)->create([
            'source' => RecordSource::MANUAL,
            'status' => RecordStatus::NEEDS_REVIEW,
            'year' => 2026,
            'week' => 38,
            'week_start_date' => '2026-09-14',
            'week_end_date' => '2026-09-20',
            'commission_percentage' => '5',
            'commission' => '5.00',
            'return_amount' => '95.00',
        ]);
        $record->details()->create([
            'affiliation' => ' AFF-123 ',
            'bank' => ' LUUM ',
            'income' => '100',
            'order' => 1,
        ]);

        $snapshot = $this->service()->snapshot($record);

        $this->assertSame('Acme', $snapshot['company']);
        $this->assertSame('2026', $snapshot['year']);
        $this->assertSame('38', $snapshot['week']);
        $this->assertSame('2026-09-14', $snapshot['week_start_date']);
        $this->assertSame('2026-09-20', $snapshot['week_end_date']);
        $this->assertSame('1', $snapshot['details[1].order']);
        $this->assertSame('AFF-123', $snapshot['details[1].affiliation']);
        $this->assertSame('5.00', $snapshot['commission_percentage']);
        $this->assertSame('LUUM', $snapshot['details[1].bank']);
        $this->assertSame('100.00', $snapshot['details[1].income']);

        // Derived values and removed movement fields are not part of the snapshot.
        foreach ([
            'commission', 'return_amount', 'details[1].branch', 'details[1].commission_percentage',
            'details[1].commission', 'details[1].return_amount',
        ] as $absent) {
            $this->assertArrayNotHasKey($absent, $snapshot);
        }
    }

    public function test_diff_compares_record_and_details_by_order(): void
    {
        $company = Company::factory()->create(['name' => 'Acme']);
        $otherCompany = Company::factory()->create(['name' => 'Contoso']);
        $record = Record::factory()->for($company)->create([
            'year' => 2026,
            'week' => 38,
            'week_start_date' => '2026-09-14',
            'week_end_date' => '2026-09-20',
            'commission_percentage' => '5.00',
            'commission' => '5.00',
            'return_amount' => '95.00',
        ]);
        $record->details()->create([
            'affiliation' => 'AFF-1',
            'bank' => 'LUUM',
            'income' => '100.00',
            'order' => 1,
        ]);

        $before = $this->service()->snapshot($record);

        $record->update([
            'company_id' => $otherCompany->id,
            'year' => 2027,
            'week' => 39,
            'week_start_date' => '2027-09-20',
            'week_end_date' => '2027-09-26',
            'commission_percentage' => '6.50',
            'commission' => '11.05',
            'return_amount' => '158.95',
        ]);
        $record->details()->delete();
        $record->details()->createMany([
            [
                'affiliation' => 'AFF-1',
                'bank' => 'BBVA',
                'income' => '120.00',
                'order' => 1,
            ],
            [
                'affiliation' => 'AFF-2',
                'bank' => 'LUUM',
                'income' => '50.00',
                'order' => 2,
            ],
        ]);

        $after = $this->service()->snapshot($record);
        $changes = collect($this->service()->diff($before, $after))->keyBy('field_name');

        $this->assertSame('Acme', $changes['company']['previous_value']);
        $this->assertSame('Contoso', $changes['company']['new_value']);
        $this->assertSame('2026', $changes['year']['previous_value']);
        $this->assertSame('2027', $changes['year']['new_value']);
        $this->assertSame('2026-09-20', $changes['week_end_date']['previous_value']);
        $this->assertSame('2027-09-26', $changes['week_end_date']['new_value']);
        $this->assertSame('100.00', $changes['details[1].income']['previous_value']);
        $this->assertSame('120.00', $changes['details[1].income']['new_value']);
        $this->assertSame('5.00', $changes['commission_percentage']['previous_value']);
        $this->assertSame('6.50', $changes['commission_percentage']['new_value']);
        $this->assertSame('LUUM', $changes['details[1].bank']['previous_value']);
        $this->assertSame('BBVA', $changes['details[1].bank']['new_value']);
        $this->assertArrayNotHasKey('commission', $changes->all());
        $this->assertArrayNotHasKey('return_amount', $changes->all());
        $this->assertNull($changes['details[2].order']['previous_value']);
        $this->assertSame('2', $changes['details[2].order']['new_value']);
        $this->assertNull($changes['details[2].income']['previous_value']);
        $this->assertSame('50.00', $changes['details[2].income']['new_value']);
    }

    public function test_diff_marks_removed_details_with_null_new_values(): void
    {
        $record = Record::factory()->create();
        $record->details()->createMany([
            [
                'affiliation' => 'AFF-1',
                'bank' => 'LUUM',
                'income' => '100.00',
                'order' => 1,
            ],
            [
                'affiliation' => 'AFF-2',
                'bank' => 'BBVA',
                'income' => '50.00',
                'order' => 2,
            ],
        ]);

        $before = $this->service()->snapshot($record);
        $record->details()->where('order', 2)->delete();
        $after = $this->service()->snapshot($record);

        $changes = collect($this->service()->diff($before, $after))->keyBy('field_name');

        $this->assertSame('50.00', $changes['details[2].income']['previous_value']);
        $this->assertNull($changes['details[2].income']['new_value']);
        $this->assertSame('2', $changes['details[2].order']['previous_value']);
        $this->assertNull($changes['details[2].order']['new_value']);
        $this->assertSame('BBVA', $changes['details[2].bank']['previous_value']);
        $this->assertNull($changes['details[2].bank']['new_value']);
        $this->assertArrayNotHasKey('details[1].income', $changes->all());
    }

    public function test_write_event_stores_one_event_with_its_changes_in_order(): void
    {
        $record = Record::factory()->create();
        $user = User::factory()->create();
        $service = $this->service();
        $changes = $service->diff(
            ['year' => '2026', 'week_end_date' => '2026-09-20', 'details[1].income' => '100.00'],
            ['year' => '2027', 'week_end_date' => '2026-09-20', 'details[1].income' => '120.00'],
        );

        $event = $service->writeEvent(
            $record,
            HistoryAction::RECORD_REOPENED,
            $user->id,
            'Se corrigió la captura',
            [$service->statusChange(RecordStatus::CONFIRMED, RecordStatus::NEEDS_REVIEW), ...$changes],
        );

        $this->assertSingleHistoryEvent($record, HistoryAction::RECORD_REOPENED, 'Se corrigió la captura', [
            ['status', RecordStatus::CONFIRMED->value, RecordStatus::NEEDS_REVIEW->value],
            ['year', '2026', '2027'],
            ['details[1].income', '100.00', '120.00'],
        ], $user->id);
        $this->assertNull($event->delivery_id);
        $this->assertDatabaseCount('history_events', 1);
        $this->assertDatabaseCount('history_changes', 3);
    }

    public function test_write_event_without_changes_stores_only_the_event(): void
    {
        $record = Record::factory()->create();
        $user = User::factory()->create();
        $snapshot = ['year' => '2026', 'details[1].income' => '100.00'];

        $this->service()->writeEvent(
            $record,
            HistoryAction::RECORD_REVIEWED,
            $user->id,
            'Sin cambios',
            $this->service()->diff($snapshot, $snapshot),
        );

        $this->assertSingleHistoryEvent($record, HistoryAction::RECORD_REVIEWED, 'Sin cambios', [], $user->id);
        $this->assertDatabaseCount('history_changes', 0);
    }

    public function test_status_change_describes_creation_and_transitions(): void
    {
        $this->assertSame(
            ['field_name' => 'status', 'previous_value' => null, 'new_value' => 'PENDING'],
            $this->service()->statusChange(null, RecordStatus::PENDING),
        );
        $this->assertSame(
            ['field_name' => 'status', 'previous_value' => 'ERROR', 'new_value' => 'CONFIRMED'],
            $this->service()->statusChange(RecordStatus::ERROR, RecordStatus::CONFIRMED),
        );
    }

    public function test_has_been_confirmed_looks_for_a_status_change_to_confirmed_of_the_same_record(): void
    {
        $record = Record::factory()->create();
        $other = Record::factory()->create();
        $user = User::factory()->create();
        $service = $this->service();

        $service->writeEvent($record, HistoryAction::RECORD_CREATED, $user->id, 'Registro creado desde imagen', [
            $service->statusChange(null, RecordStatus::PENDING),
        ]);
        $service->writeEvent($record, HistoryAction::RECORD_REVIEWED, $user->id, 'Revisión', [
            ['field_name' => 'week', 'previous_value' => 'CONFIRMED', 'new_value' => 'CONFIRMED'],
        ]);
        $this->assertFalse($service->hasBeenConfirmed($record));

        $service->writeEvent($other, HistoryAction::RECORD_CREATED, $user->id, 'Registro creado manualmente', [
            $service->statusChange(null, RecordStatus::CONFIRMED),
        ]);
        $this->assertFalse($service->hasBeenConfirmed($record));
        $this->assertTrue($service->hasBeenConfirmed($other));

        $service->writeEvent($record, HistoryAction::RECORD_CONFIRMED, $user->id, 'Registro de imagen confirmado', [
            $service->statusChange(RecordStatus::NEEDS_REVIEW, RecordStatus::CONFIRMED),
        ]);
        $this->assertTrue($service->hasBeenConfirmed($record));
    }

    private function service(): RecordHistoryService
    {
        return app(RecordHistoryService::class);
    }
}
