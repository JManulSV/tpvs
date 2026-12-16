<?php

namespace Tests\Feature\Records;

use App\Domain\Records\Actions\DeleteRecord;
use App\Enums\AiProcessingStatus;
use App\Enums\HistoryAction;
use App\Enums\RecordSource;
use App\Enums\RecordStatus;
use App\Enums\UserRole;
use App\Models\AiProcessing;
use App\Models\Company;
use App\Models\Delivery;
use App\Models\DeliveryCashDenomination;
use App\Models\HistoryChange;
use App\Models\HistoryEvent;
use App\Models\Image;
use App\Models\Record;
use App\Models\RecordDetail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Mockery;
use PhpOffice\PhpSpreadsheet\IOFactory;
use RuntimeException;
use Tests\TestCase;

class DeleteRecordTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Record::flushEventListeners();

        parent::tearDown();
    }

    public function test_deletion_requires_authentication_and_editor_role(): void
    {
        $record = Record::factory()->create(['status' => RecordStatus::NEEDS_REVIEW]);

        $this->deleteJson('/api/records/'.$record->id)->assertUnauthorized();

        $this->actingAs(User::factory()->create(['role' => UserRole::VIEWER]), 'web')
            ->deleteJson('/api/records/'.$record->id)
            ->assertForbidden();

        $this->assertDatabaseHas('records', ['id' => $record->id]);
    }

    public function test_editor_deletes_needs_review_record_with_all_dependent_rows_and_image_file(): void
    {
        Storage::fake('record_images');
        Storage::disk('record_images')->put('reviewed.png', 'image-bytes');

        $editor = User::factory()->create(['role' => UserRole::EDITOR]);
        $company = Company::factory()->create();
        $record = Record::factory()->for($company)->create(['status' => RecordStatus::NEEDS_REVIEW]);
        RecordDetail::factory()->for($record)->create(['order' => 1]);
        $image = Image::factory()->for($record, 'record')->create(['file_path' => 'reviewed.png']);
        $processing = AiProcessing::factory()->for($image)->create([
            'status' => AiProcessingStatus::NEEDS_REVIEW,
        ]);
        $event = HistoryEvent::factory()->for($record, 'record')->create([
            'action' => HistoryAction::RECORD_REVIEWED,
            'user_id' => $editor->id,
        ]);
        $change = HistoryChange::factory()->create(['history_event_id' => $event->id]);

        $this->actingAs($editor, 'web')
            ->deleteJson('/api/records/'.$record->id)
            ->assertNoContent();

        $this->assertDatabaseMissing('records', ['id' => $record->id]);
        $this->assertDatabaseMissing('record_details', ['record_id' => $record->id]);
        $this->assertDatabaseMissing('images', ['id' => $image->id]);
        $this->assertDatabaseMissing('ai_processings', ['id' => $processing->id]);
        $this->assertDatabaseMissing('history_events', ['id' => $event->id]);
        $this->assertDatabaseMissing('history_changes', ['id' => $change->id]);
        $this->assertDatabaseHas('companies', ['id' => $company->id]);
        Storage::disk('record_images')->assertMissing('reviewed.png');
    }

    public function test_editor_deletes_error_record(): void
    {
        $editor = User::factory()->create(['role' => UserRole::EDITOR]);
        $record = Record::factory()->create(['status' => RecordStatus::ERROR]);

        $this->actingAs($editor, 'web')
            ->deleteJson('/api/records/'.$record->id)
            ->assertNoContent();

        $this->assertDatabaseMissing('records', ['id' => $record->id]);
    }

    public function test_editor_deletes_confirmed_record_together_with_its_delivery(): void
    {
        $editor = User::factory()->create(['role' => UserRole::EDITOR]);
        $record = Record::factory()->create(['status' => RecordStatus::CONFIRMED]);
        $delivery = Delivery::factory()->for($record, 'record')->create();
        $denomination = DeliveryCashDenomination::factory()->for($delivery)->create();
        $event = HistoryEvent::factory()->for($record, 'record')->create([
            'action' => HistoryAction::RECORD_CONFIRMED,
            'user_id' => $editor->id,
        ]);

        $this->actingAs($editor, 'web')
            ->deleteJson('/api/records/'.$record->id)
            ->assertNoContent();

        $this->assertDatabaseMissing('records', ['id' => $record->id]);
        $this->assertDatabaseMissing('deliveries', ['id' => $delivery->id]);
        $this->assertDatabaseMissing('delivery_cash_denominations', ['id' => $denomination->id]);
        $this->assertDatabaseMissing('history_events', ['id' => $event->id]);
    }

    /**
     * SPEC 39 (F9): a deleted CONFIRMED record leaves the monthly report and the
     * Excel export. It is reported before deletion, so the test is not vacuous.
     */
    public function test_a_deleted_confirmed_record_leaves_the_report_and_the_excel_export(): void
    {
        $editor = User::factory()->create(['role' => UserRole::EDITOR]);
        $company = Company::factory()->create(['name' => 'Empresa Borrada F9']);
        $record = Record::factory()->for($company)->create([
            'status' => RecordStatus::CONFIRMED,
            'source' => RecordSource::MANUAL,
            'year' => 2026,
            'week' => 38,
            'week_start_date' => '2026-09-14',
            'week_end_date' => '2026-09-20',
            'commission_percentage' => '2.00',
            'commission' => '200.00',
            'return_amount' => '9800.00',
        ]);
        RecordDetail::factory()->for($record)->create([
            'order' => 1,
            'income' => '10000.00',
            'affiliation' => 'AFF-F9',
            'bank' => 'LUUM',
        ]);

        $this->actingAs($editor, 'web');

        $before = $this->getJson('/api/reports?year=2026&month=9')->assertOk()->json('data');
        $this->assertContains($record->id, array_column($before['records'], 'id'));
        $this->assertContains('Empresa Borrada F9', $this->reportWorkbookValues('/api/documents/excel?year=2026&month=9'));

        $this->deleteJson('/api/records/'.$record->id)->assertNoContent();

        $after = $this->getJson('/api/reports?year=2026&month=9')->assertOk()->json('data');
        $this->assertNotContains($record->id, array_column($after['records'], 'id'));
        $this->assertSame(0, $after['totals']['records_count']);
        $this->assertNotContains('Empresa Borrada F9', $this->reportWorkbookValues('/api/documents/excel?year=2026&month=9'));
    }

    /**
     * @return list<string|float>
     */
    private function reportWorkbookValues(string $uri): array
    {
        $response = $this->get($uri)->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'test-xlsx-');
        file_put_contents($path, $response->streamedContent());

        try {
            $spreadsheet = IOFactory::load($path);
        } finally {
            @unlink($path);
        }

        $values = [];
        foreach ($spreadsheet->getAllSheets() as $sheet) {
            foreach ($sheet->toArray(null, true, false, false) as $row) {
                foreach ($row as $value) {
                    if ($value !== null && $value !== '') {
                        $values[] = is_int($value) ? (float) $value : $value;
                    }
                }
            }
        }

        return $values;
    }

    public function test_the_cancel_endpoint_no_longer_exists(): void
    {
        $editor = User::factory()->create(['role' => UserRole::EDITOR]);
        $record = Record::factory()->create(['status' => RecordStatus::NEEDS_REVIEW]);

        $this->actingAs($editor, 'web')
            ->postJson('/api/records/'.$record->id.'/cancel', ['reason' => 'Duplicated'])
            ->assertNotFound();

        $this->assertDatabaseHas('records', ['id' => $record->id, 'status' => RecordStatus::NEEDS_REVIEW->value]);
    }

    public function test_pending_and_processing_records_cannot_be_deleted(): void
    {
        $editor = User::factory()->create(['role' => UserRole::EDITOR]);

        foreach ([RecordStatus::PENDING, RecordStatus::PROCESSING] as $status) {
            $record = Record::factory()->create(['status' => $status]);
            $event = HistoryEvent::factory()->for($record, 'record')->create();

            $this->actingAs($editor, 'web')
                ->deleteJson('/api/records/'.$record->id)
                ->assertStatus(409)
                ->assertJsonPath('code', 'RECORD_DELETION_BLOCKED')
                ->assertJsonPath('details.reason', 'INVALID_STATE');

            $this->assertDatabaseHas('records', ['id' => $record->id, 'status' => $status->value]);
            $this->assertDatabaseHas('history_events', ['id' => $event->id]);
        }
    }

    public function test_delete_rejects_a_body_with_fields(): void
    {
        $editor = User::factory()->create(['role' => UserRole::EDITOR]);
        $record = Record::factory()->create(['status' => RecordStatus::NEEDS_REVIEW]);

        $this->actingAs($editor, 'web')
            ->deleteJson('/api/records/'.$record->id, ['reason' => 'Duplicated'])
            ->assertUnprocessable();

        $this->assertDatabaseHas('records', ['id' => $record->id]);
    }

    public function test_deletion_is_rolled_back_and_keeps_image_file_when_a_step_fails(): void
    {
        Storage::fake('record_images');
        Storage::disk('record_images')->put('kept.png', 'image-bytes');

        $record = Record::factory()->create(['status' => RecordStatus::NEEDS_REVIEW]);
        Image::factory()->for($record, 'record')->create(['file_path' => 'kept.png']);
        $event = HistoryEvent::factory()->for($record, 'record')->create();

        Record::deleting(static function (): void {
            throw new RuntimeException('Simulated failure before the record row is removed.');
        });

        $editor = User::factory()->create(['role' => UserRole::EDITOR]);

        try {
            $this->app->make(DeleteRecord::class)->handle($record, $editor->id);
            $this->fail('The deletion should have failed.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated failure before the record row is removed.', $exception->getMessage());
        }

        $this->assertDatabaseHas('records', ['id' => $record->id]);
        $this->assertDatabaseHas('images', ['record_id' => $record->id]);
        $this->assertDatabaseHas('history_events', ['id' => $event->id]);
        Storage::disk('record_images')->assertExists('kept.png');
    }

    public function test_deletion_writes_one_log_line_without_supplier_data(): void
    {
        Storage::fake('record_images');

        $editor = User::factory()->create(['role' => UserRole::EDITOR]);
        $company = Company::factory()->create(['name' => 'Acme Secreta']);
        $record = Record::factory()->for($company)->create(['status' => RecordStatus::ERROR]);
        Image::factory()->for($record, 'record')->create(['file_path' => 'logged.png']);

        Log::shouldReceive('info')
            ->once()
            ->with(Mockery::on(static function (string $message) use ($editor, $record, $company): bool {
                return str_starts_with($message, 'record.deleted ')
                    && str_contains($message, 'user_id='.$editor->id)
                    && str_contains($message, 'record_id='.$record->id)
                    && str_contains($message, 'company_id='.$company->id)
                    && str_contains($message, 'previous_status=ERROR')
                    && str_contains($message, 'images=1')
                    && ! str_contains($message, 'Acme Secreta');
            }));
        Log::shouldReceive('info')->zeroOrMoreTimes();

        $this->actingAs($editor, 'web')
            ->deleteJson('/api/records/'.$record->id)
            ->assertNoContent();
    }
}
