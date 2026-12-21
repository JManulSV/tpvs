<?php

namespace Tests\Feature;

use App\Models\AiProcessing;
use App\Models\Company;
use App\Models\CompanyReceiver;
use App\Models\Delivery;
use App\Models\DeliveryCashDenomination;
use App\Models\HistoryChange;
use App\Models\HistoryEvent;
use App\Models\Image;
use App\Models\Record;
use App\Models\RecordDetail;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DatabaseSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_complete_record_aggregate_and_relationships_can_be_persisted(): void
    {
        $user = User::factory()->create();
        $company = Company::factory()->create();
        $record = Record::factory()->for($company)->create();
        $details = RecordDetail::factory()->for($record)->count(2)->sequence(
            ['order' => 1, 'affiliation' => 'AFF-FIRST', 'bank' => 'LUUM'],
            ['order' => 2, 'affiliation' => 'AFF-SECOND', 'bank' => 'BBVA'],
        )->create();
        $image = Image::factory()->for($record)->create();
        $processing = AiProcessing::factory()->for($image)->create();
        $delivery = Delivery::factory()->for($record)->create();
        $denomination = DeliveryCashDenomination::factory()->for($delivery)->create();
        $event = HistoryEvent::factory()->for($record)->for($user)->create([
            'delivery_id' => $delivery->id,
        ]);
        $change = HistoryChange::factory()->for($event, 'event')->create();

        $record->load('company', 'details', 'image.aiProcessing', 'delivery.cashDenominations', 'historyEvents.changes');

        $this->assertTrue($record->company->is($company));
        $this->assertCount(2, $record->details);
        $this->assertSame([1, 2], $record->details->pluck('order')->all());
        $this->assertSame(['AFF-FIRST', 'AFF-SECOND'], $record->details->pluck('affiliation')->all());
        $this->assertSame(['LUUM', 'BBVA'], $record->details->pluck('bank')->all());
        $this->assertTrue($record->image->is($image));
        $this->assertTrue($record->image->aiProcessing->is($processing));
        $this->assertTrue($record->delivery->is($delivery));
        $this->assertTrue($record->delivery->cashDenominations->first()->is($denomination));
        $this->assertTrue($record->historyEvents->first()->is($event));
        $this->assertTrue($record->historyEvents->first()->changes->first()->is($change));
        $this->assertTrue($event->user->is($user));
        $this->assertTrue($event->delivery->is($delivery));
        $this->assertTrue($user->historyEvents->first()->is($event));
        $this->assertTrue($delivery->historyEvents->first()->is($event));
        $this->assertTrue($change->event->is($event));
    }

    public function test_history_is_split_into_events_and_changes(): void
    {
        $this->assertFalse(Schema::hasTable('histories'));

        $this->assertEqualsCanonicalizing(
            ['id', 'record_id', 'delivery_id', 'user_id', 'action', 'reason', 'created_at'],
            Schema::getColumnListing('history_events'),
        );
        $this->assertEqualsCanonicalizing(
            ['id', 'history_event_id', 'field_name', 'previous_value', 'new_value'],
            Schema::getColumnListing('history_changes'),
        );
    }

    public function test_history_tables_have_the_expected_foreign_keys(): void
    {
        $this->assertEqualsCanonicalizing([
            ['record_id', 'records', 'restrict'],
            ['delivery_id', 'deliveries', 'restrict'],
            ['user_id', 'users', 'restrict'],
        ], $this->foreignKeys('history_events'));

        $this->assertEqualsCanonicalizing([
            ['history_event_id', 'history_events', 'cascade'],
        ], $this->foreignKeys('history_changes'));
    }

    public function test_history_tables_have_the_expected_indexes(): void
    {
        $this->assertEqualsCanonicalizing(
            [['id'], ['record_id'], ['delivery_id'], ['user_id'], ['action'], ['created_at']],
            array_column(Schema::getIndexes('history_events'), 'columns'),
        );
        $this->assertEqualsCanonicalizing(
            [['id'], ['history_event_id']],
            array_column(Schema::getIndexes('history_changes'), 'columns'),
        );
    }

    public function test_history_event_columns_are_required_except_delivery(): void
    {
        $nullable = collect(Schema::getColumns('history_events'))->pluck('nullable', 'name');

        $this->assertFalse($nullable['record_id']);
        $this->assertTrue($nullable['delivery_id']);
        $this->assertFalse($nullable['user_id']);
        $this->assertFalse($nullable['action']);
        $this->assertFalse($nullable['reason']);
        $this->assertFalse($nullable['created_at']);
        $this->assertFalse(collect(Schema::getColumns('history_changes'))->pluck('nullable', 'name')['history_event_id']);
    }

    public function test_deleting_a_history_event_deletes_its_changes(): void
    {
        $event = HistoryEvent::factory()->create();
        HistoryChange::factory()->for($event, 'event')->count(2)->create();

        $event->delete();

        $this->assertSame(0, HistoryChange::query()->count());
    }

    public function test_a_record_with_history_events_cannot_be_deleted(): void
    {
        $event = HistoryEvent::factory()->create();

        $this->expectException(QueryException::class);

        $event->record->delete();
    }

    public function test_company_receivers_have_the_expected_indexes(): void
    {
        $indexes = collect(Schema::getIndexes('company_receivers'))->keyBy('name');

        $this->assertTrue($indexes['company_receivers_company_normalized_name_unique']['unique']);
        $this->assertTrue($indexes['company_receivers_one_default_per_company']['unique']);
        $this->assertSame(['company_id'], $indexes['company_receivers_one_default_per_company']['columns']);
    }

    public function test_company_receiver_name_cannot_be_blank(): void
    {
        $company = Company::factory()->create();

        $this->expectException(QueryException::class);

        DB::table('company_receivers')->insert([
            'company_id' => $company->id,
            'name' => '   ',
            'is_default' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_a_company_can_have_only_one_default_receiver(): void
    {
        $company = Company::factory()->create();
        CompanyReceiver::factory()->for($company)->create(['is_default' => true]);

        $this->expectException(QueryException::class);

        CompanyReceiver::factory()->for($company)->create(['is_default' => true]);
    }

    public function test_company_receiver_names_are_unique_per_company_ignoring_case_and_spaces(): void
    {
        $company = Company::factory()->create();
        CompanyReceiver::factory()->for($company)->create(['name' => 'Ana López']);

        $this->expectException(QueryException::class);

        CompanyReceiver::factory()->for($company)->create(['name' => '  ana lópez ']);
    }

    public function test_a_record_cannot_have_more_than_one_active_image(): void
    {
        $record = Record::factory()->create();
        Image::factory()->for($record)->create();

        $this->expectException(QueryException::class);

        Image::factory()->for($record)->create();
    }

    public function test_an_image_cannot_have_more_than_one_ai_processing_row(): void
    {
        $image = Image::factory()->create();
        AiProcessing::factory()->for($image)->create();

        $this->expectException(QueryException::class);

        AiProcessing::factory()->for($image)->create();
    }

    public function test_a_record_cannot_have_more_than_one_delivery(): void
    {
        $record = Record::factory()->create();
        Delivery::factory()->for($record)->create();

        $this->expectException(QueryException::class);

        Delivery::factory()->for($record)->create();
    }

    public function test_a_delivery_cannot_repeat_a_cash_denomination(): void
    {
        $delivery = Delivery::factory()->create();
        DeliveryCashDenomination::factory()->for($delivery)->create(['value' => 0.50]);

        $this->expectException(QueryException::class);

        DeliveryCashDenomination::factory()->for($delivery)->create(['value' => 0.50]);
    }

    public function test_cash_denomination_quantity_must_be_positive(): void
    {
        $this->expectException(QueryException::class);

        DeliveryCashDenomination::factory()->create(['quantity' => 0]);
    }

    public function test_cash_denomination_value_must_be_official(): void
    {
        $this->expectException(QueryException::class);

        DeliveryCashDenomination::factory()->create(['value' => 7.00]);
    }

    public function test_record_commission_percentage_must_be_between_zero_and_one_hundred(): void
    {
        $this->expectException(QueryException::class);

        Record::factory()->create(['commission_percentage' => '100.01']);
    }

    public function test_record_commission_cannot_be_negative(): void
    {
        $this->expectException(QueryException::class);

        Record::factory()->create(['commission' => '-0.01']);
    }

    public function test_record_return_amount_cannot_be_negative(): void
    {
        $this->expectException(QueryException::class);

        Record::factory()->create(['return_amount' => '-0.01']);
    }

    public function test_delivery_requested_cash_amount_cannot_exceed_the_prepared_return(): void
    {
        $this->expectException(QueryException::class);

        Delivery::factory()->create([
            'prepared_return_amount' => '200.00',
            'requested_cash_amount' => '200.01',
            'cash_amount' => '200.01',
        ]);
    }

    public function test_delivery_requested_cash_amount_cannot_be_negative(): void
    {
        $this->expectException(QueryException::class);

        Delivery::factory()->create(['requested_cash_amount' => '-0.01', 'cash_amount' => '0.00']);
    }

    public function test_delivery_cash_commission_percentage_must_be_between_zero_and_one_hundred(): void
    {
        $this->expectException(QueryException::class);

        Delivery::factory()->create(['cash_commission_percentage' => '100.01']);
    }

    public function test_delivery_cash_commission_cannot_be_negative(): void
    {
        $this->expectException(QueryException::class);

        Delivery::factory()->create(['cash_commission' => '-0.01']);
    }

    public function test_delivery_cash_amount_cannot_be_negative(): void
    {
        $this->expectException(QueryException::class);

        Delivery::factory()->create(['cash_amount' => '-0.01']);
    }

    /**
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private function foreignKeys(string $table): array
    {
        return array_map(
            fn (array $key) => [implode(',', $key['columns']), $key['foreign_table'], $key['on_delete']],
            Schema::getForeignKeys($table),
        );
    }
}
