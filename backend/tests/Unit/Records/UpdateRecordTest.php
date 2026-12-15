<?php

namespace Tests\Unit\Records;

use App\Domain\Records\Actions\UpdateRecord;
use App\Domain\Records\Exceptions\RecordUpdateBlocked;
use App\Enums\HistoryAction;
use App\Enums\RecordStatus;
use App\Models\Company;
use App\Models\Record;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Concerns\AssertsHistoryEvents;
use Tests\TestCase;

class UpdateRecordTest extends TestCase
{
    use AssertsHistoryEvents, RefreshDatabase;

    public function test_editing_a_confirmed_record_replaces_details_and_returns_it_to_review(): void
    {
        $user = User::factory()->create();
        $record = $this->confirmedRecord();

        $updated = app(UpdateRecord::class)->handle($record, $this->payload($record, income: '2000.00'), $user->id);

        $this->assertSame(RecordStatus::NEEDS_REVIEW, $updated->status);
        $this->assertSame(['2000.00'], $updated->details()->pluck('income')->all());
        $this->assertDatabaseHas('records', [
            'id' => $record->id,
            'commission_percentage' => '10.00',
            'commission' => '200.00',
            'return_amount' => '1800.00',
        ]);
        $this->assertSingleHistoryEvent($record, HistoryAction::RECORD_REOPENED, 'Corrección de ingreso', [
            ['status', RecordStatus::CONFIRMED->value, RecordStatus::NEEDS_REVIEW->value],
            ['details[1].income', '1000.00', '2000.00'],
        ], $user->id);
    }

    public function test_a_confirmed_record_without_changes_is_blocked_and_untouched(): void
    {
        $user = User::factory()->create();
        $record = $this->confirmedRecord();

        try {
            app(UpdateRecord::class)->handle($record, $this->payload($record, income: '1000.00'), $user->id);
            $this->fail('Expected the update to be blocked.');
        } catch (RecordUpdateBlocked $blocked) {
            $this->assertSame('RECORD_UPDATE_NO_CHANGES', $blocked->errorCode);
            $this->assertSame(422, $blocked->status);
        }

        $this->assertSame(RecordStatus::CONFIRMED, $record->fresh()->status);
        $this->assertNoHistoryWritten();
    }

    public function test_a_canceled_record_cannot_be_updated(): void
    {
        $record = Record::factory()->create(['status' => RecordStatus::CANCELED]);

        $this->expectExceptionObject(RecordUpdateBlocked::invalidState());

        app(UpdateRecord::class)->handle($record, $this->payload($record, income: '1000.00'), User::factory()->create()->id);
    }

    public function test_an_update_without_reason_writes_an_event_with_an_empty_reason(): void
    {
        $user = User::factory()->create();
        $record = $this->confirmedRecord();
        $payload = $this->payload($record, income: '2000.00');
        unset($payload['reason']);

        app(UpdateRecord::class)->handle($record, $payload, $user->id);

        $this->assertSingleHistoryEvent($record, HistoryAction::RECORD_REOPENED, '', [
            ['status', RecordStatus::CONFIRMED->value, RecordStatus::NEEDS_REVIEW->value],
            ['details[1].income', '1000.00', '2000.00'],
        ], $user->id);
    }

    private function confirmedRecord(): Record
    {
        $record = Record::factory()->for(Company::factory())->create([
            'status' => RecordStatus::CONFIRMED,
            'year' => 2026,
            'week' => 38,
            'week_start_date' => '2026-09-14',
            'week_end_date' => '2026-09-20',
            'commission_percentage' => '10.00',
            'commission' => '100.00',
            'return_amount' => '900.00',
        ]);
        $record->details()->create([
            'affiliation' => 'AFF-1',
            'bank' => 'LUUM',
            'income' => '1000.00',
            'order' => 1,
        ]);

        return $record;
    }

    /** @return array<string, mixed> */
    private function payload(Record $record, string $income): array
    {
        return [
            'company_id' => $record->company_id,
            'year' => 2026,
            'week' => 38,
            'week_start_date' => '2026-09-14',
            'week_end_date' => '2026-09-20',
            'commission_percentage' => '10.00',
            'details' => [
                ['affiliation' => 'AFF-1', 'bank' => 'LUUM', 'income' => $income],
            ],
            'reason' => 'Corrección de ingreso',
        ];
    }
}
