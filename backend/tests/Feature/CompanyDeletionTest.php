<?php

namespace Tests\Feature;

use App\Domain\AI\AIService;
use App\Domain\AI\ExtractionValidator;
use App\Domain\AI\RecordExtractionService;
use App\Domain\Companies\Actions\DeleteCompany;
use App\Enums\AiProcessingStatus;
use App\Enums\RecordSource;
use App\Enums\RecordStatus;
use App\Enums\UserRole;
use App\Jobs\ProcessImageJob;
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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class CompanyDeletionTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Company::flushEventListeners();

        parent::tearDown();
    }

    public function test_deletion_requires_authentication(): void
    {
        $company = Company::factory()->create(['name' => 'Acme']);

        $this->deleteJson('/api/companies/'.$company->id, ['confirm_name' => 'Acme'])
            ->assertUnauthorized();
    }

    public function test_viewer_cannot_delete_company(): void
    {
        $company = Company::factory()->create(['name' => 'Acme']);
        $viewer = User::factory()->create(['role' => UserRole::VIEWER]);

        $this->actingAs($viewer, 'web')
            ->deleteJson('/api/companies/'.$company->id, ['confirm_name' => 'Acme'])
            ->assertForbidden();

        $this->assertDatabaseHas('companies', ['id' => $company->id]);
    }

    public function test_unknown_company_returns_not_found(): void
    {
        $editor = User::factory()->create(['role' => UserRole::EDITOR]);

        $this->actingAs($editor, 'web')
            ->deleteJson('/api/companies/999999', ['confirm_name' => 'Acme'])
            ->assertNotFound();
    }

    public function test_missing_or_mismatched_confirmation_is_rejected_without_deleting(): void
    {
        $company = Company::factory()->create(['name' => 'Acme']);
        Record::factory()->for($company)->create(['status' => RecordStatus::CONFIRMED]);
        $editor = User::factory()->create(['role' => UserRole::EDITOR]);

        $this->actingAs($editor, 'web')
            ->deleteJson('/api/companies/'.$company->id)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['confirm_name']);

        $this->actingAs($editor, 'web')
            ->deleteJson('/api/companies/'.$company->id, ['confirm_name' => 'acme'])
            ->assertUnprocessable()
            ->assertJsonPath(
                'errors.confirm_name.0',
                'The confirmation name does not match the company name.',
            );

        $this->assertDatabaseHas('companies', ['id' => $company->id]);
        $this->assertDatabaseCount('records', 1);
    }

    public function test_editor_deletes_company_and_every_derived_row_but_not_other_companies(): void
    {
        Storage::fake('record_images');

        $company = Company::factory()->create(['name' => 'Acme']);
        $other = Company::factory()->create(['name' => 'Beta']);
        $editor = User::factory()->create(['role' => UserRole::EDITOR]);

        $record = Record::factory()->for($company)->create(['status' => RecordStatus::CONFIRMED]);
        RecordDetail::factory()->for($record)->create();
        $image = Image::factory()->for($record, 'record')->create();
        AiProcessing::factory()->for($image, 'image')->create();
        $delivery = Delivery::factory()->for($record)->create();
        DeliveryCashDenomination::factory()->for($delivery)->create();
        $event = HistoryEvent::factory()->for($record, 'record')->create();
        HistoryChange::factory()->create(['history_event_id' => $event->id]);

        $otherRecord = Record::factory()->for($other)->create(['status' => RecordStatus::CONFIRMED]);
        RecordDetail::factory()->for($otherRecord)->create();
        $otherImage = Image::factory()->for($otherRecord, 'record')->create();
        AiProcessing::factory()->for($otherImage, 'image')->create();
        $otherDelivery = Delivery::factory()->for($otherRecord)->create();
        DeliveryCashDenomination::factory()->for($otherDelivery)->create();
        $otherEvent = HistoryEvent::factory()->for($otherRecord, 'record')->create();
        HistoryChange::factory()->create(['history_event_id' => $otherEvent->id]);

        $this->actingAs($editor, 'web')
            ->deleteJson('/api/companies/'.$company->id, ['confirm_name' => 'Acme'])
            ->assertNoContent();

        $this->assertDatabaseMissing('companies', ['id' => $company->id]);
        $this->assertDatabaseMissing('records', ['id' => $record->id]);
        $this->assertDatabaseMissing('record_details', ['record_id' => $record->id]);
        $this->assertDatabaseMissing('images', ['record_id' => $record->id]);
        $this->assertDatabaseMissing('ai_processings', ['image_id' => $image->id]);
        $this->assertDatabaseMissing('deliveries', ['record_id' => $record->id]);
        $this->assertDatabaseMissing('delivery_cash_denominations', ['delivery_id' => $delivery->id]);
        $this->assertDatabaseMissing('history_events', ['record_id' => $record->id]);
        $this->assertDatabaseMissing('history_changes', ['history_event_id' => $event->id]);

        $this->assertDatabaseHas('companies', ['id' => $other->id, 'name' => 'Beta']);
        $this->assertDatabaseHas('records', ['id' => $otherRecord->id]);
        $this->assertDatabaseHas('images', ['id' => $otherImage->id]);
        $this->assertDatabaseHas('ai_processings', ['image_id' => $otherImage->id]);
        $this->assertDatabaseHas('deliveries', ['id' => $otherDelivery->id]);
        $this->assertDatabaseHas('delivery_cash_denominations', ['delivery_id' => $otherDelivery->id]);
        $this->assertDatabaseHas('history_events', ['id' => $otherEvent->id]);
        $this->assertDatabaseHas('history_changes', ['history_event_id' => $otherEvent->id]);
    }

    public function test_deleting_company_removes_its_image_files_from_disk(): void
    {
        Storage::fake('record_images');
        Storage::disk('record_images')->put('own.jpg', 'own-bytes');
        Storage::disk('record_images')->put('kept.jpg', 'kept-bytes');

        $company = Company::factory()->create(['name' => 'Acme']);
        $record = Record::factory()->for($company)->create();
        Image::factory()->for($record, 'record')->create(['file_path' => 'own.jpg']);

        $otherRecord = Record::factory()->for(Company::factory()->create(['name' => 'Beta']))->create();
        Image::factory()->for($otherRecord, 'record')->create(['file_path' => 'kept.jpg']);

        $editor = User::factory()->create(['role' => UserRole::EDITOR]);

        $this->actingAs($editor, 'web')
            ->deleteJson('/api/companies/'.$company->id, ['confirm_name' => 'Acme'])
            ->assertNoContent();

        Storage::disk('record_images')->assertMissing('own.jpg');
        Storage::disk('record_images')->assertExists('kept.jpg');
    }

    public function test_deletion_is_rolled_back_when_a_step_fails(): void
    {
        Storage::fake('record_images');
        Storage::disk('record_images')->put('own.jpg', 'own-bytes');

        $company = Company::factory()->create(['name' => 'Acme']);
        $record = Record::factory()->for($company)->create(['status' => RecordStatus::CONFIRMED]);
        Image::factory()->for($record, 'record')->create(['file_path' => 'own.jpg']);
        $event = HistoryEvent::factory()->for($record, 'record')->create();
        HistoryChange::factory()->create(['history_event_id' => $event->id]);

        Company::deleting(static function (): void {
            throw new RuntimeException('Simulated failure before the company row is removed.');
        });

        $user = User::factory()->create(['role' => UserRole::EDITOR]);

        try {
            $this->app->make(DeleteCompany::class)->handle($company, $user->id);
            $this->fail('The deletion should have failed.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated failure before the company row is removed.', $exception->getMessage());
        }

        $this->assertDatabaseHas('companies', ['id' => $company->id]);
        $this->assertDatabaseHas('records', ['id' => $record->id]);
        $this->assertDatabaseHas('images', ['record_id' => $record->id]);
        $this->assertDatabaseHas('history_events', ['id' => $event->id]);
        $this->assertDatabaseHas('history_changes', ['history_event_id' => $event->id]);
        Storage::disk('record_images')->assertExists('own.jpg');
    }

    public function test_deletion_removes_the_company_receivers_and_leaves_other_companies_untouched(): void
    {
        $company = Company::factory()->create(['name' => 'Acme']);
        $other = Company::factory()->create(['name' => 'Beta']);
        CompanyReceiver::factory()->for($company)->create(['name' => 'Ana', 'is_default' => true]);
        CompanyReceiver::factory()->for($company)->create(['name' => 'Luis']);
        $kept = CompanyReceiver::factory()->for($other)->create(['name' => 'Ana']);
        $editor = User::factory()->create(['role' => UserRole::EDITOR]);

        $this->actingAs($editor, 'web')
            ->deleteJson('/api/companies/'.$company->id, ['confirm_name' => 'Acme'])
            ->assertNoContent();

        $this->assertDatabaseCount('company_receivers', 1);
        $this->assertDatabaseHas('company_receivers', ['id' => $kept->id, 'company_id' => $other->id]);
    }

    public function test_deletion_writes_one_company_deleted_log_line_with_counts(): void
    {
        Storage::fake('record_images');

        $company = Company::factory()->create(['name' => 'Acme']);
        $record = Record::factory()->for($company)->create(['status' => RecordStatus::CONFIRMED]);
        Image::factory()->for($record, 'record')->create();
        Delivery::factory()->for($record)->create();
        $event = HistoryEvent::factory()->for($record, 'record')->create();
        $editor = User::factory()->create(['role' => UserRole::EDITOR]);

        Log::spy();

        $this->actingAs($editor, 'web')
            ->deleteJson('/api/companies/'.$company->id, ['confirm_name' => 'Acme'])
            ->assertNoContent();

        Log::shouldHaveReceived('info')->once()->with(sprintf(
            'company.deleted user_id=%d company_id=%d company_name="Acme" records=1 deliveries=1 images=1 history_events=1',
            $editor->id,
            $company->id,
        ));
    }

    public function test_pending_image_job_of_a_deleted_company_finishes_quietly_without_calling_the_provider(): void
    {
        $this->assertAiJobOfDeletedCompanyFinishesQuietly(AiProcessingStatus::PENDING);
    }

    public function test_processing_image_job_of_a_deleted_company_finishes_quietly_without_calling_the_provider(): void
    {
        $this->assertAiJobOfDeletedCompanyFinishesQuietly(AiProcessingStatus::PROCESSING);
    }

    public function test_deleted_company_disappears_from_records_and_dashboard(): void
    {
        Storage::fake('record_images');

        $editor = User::factory()->create(['role' => UserRole::EDITOR]);
        $deleted = Company::factory()->create(['name' => 'Borrada Zeta']);
        $kept = Company::factory()->create(['name' => 'Conservada Beta']);
        Record::factory()->for($deleted)->create(['status' => RecordStatus::CONFIRMED]);
        Record::factory()->for($kept)->create(['status' => RecordStatus::CONFIRMED]);

        $this->actingAs($editor, 'web')
            ->deleteJson('/api/companies/'.$deleted->id, ['confirm_name' => 'Borrada Zeta'])
            ->assertNoContent();

        // Positive control: the kept company is visible, so the endpoint really returned data.
        $this->actingAs($editor, 'web')
            ->getJson('/api/records')
            ->assertOk()
            ->assertJsonFragment(['name' => 'Conservada Beta'])
            ->assertDontSee('Borrada Zeta');

        $this->actingAs($editor, 'web')
            ->getJson('/api/dashboard')
            ->assertOk()
            ->assertDontSee('Borrada Zeta');
    }

    private function assertAiJobOfDeletedCompanyFinishesQuietly(AiProcessingStatus $status): void
    {
        Storage::fake('record_images');
        Storage::disk('record_images')->put('pending.png', 'image-bytes');

        $company = Company::factory()->create(['name' => 'Acme']);
        $record = Record::factory()->for($company)->create([
            'source' => RecordSource::IMAGE,
            'status' => RecordStatus::PENDING,
        ]);
        $image = Image::factory()->for($record, 'record')->create(['file_path' => 'pending.png']);
        $processing = AiProcessing::factory()->for($image, 'image')->create([
            'status' => $status,
            'result' => null,
            'error_message' => null,
            'started_at' => null,
            'completed_at' => null,
        ]);

        $this->mock(AIService::class, function ($mock): void {
            $mock->shouldNotReceive('extract');
        });

        $user = User::factory()->create(['role' => UserRole::EDITOR]);
        $this->app->make(DeleteCompany::class)->handle($company, $user->id);

        $job = new ProcessImageJob($processing->id);
        $job->handle(
            app(AIService::class),
            app(ExtractionValidator::class),
            app(RecordExtractionService::class),
        );
        $job->failed(new RuntimeException('Late failure after the company was deleted.'));

        $this->assertDatabaseMissing('ai_processings', ['id' => $processing->id]);
        $this->assertDatabaseMissing('records', ['id' => $record->id]);
        Storage::disk('record_images')->assertMissing('pending.png');
    }
}
