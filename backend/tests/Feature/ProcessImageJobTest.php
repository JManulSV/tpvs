<?php

namespace Tests\Feature;

use App\Domain\AI\AIService;
use App\Domain\AI\DTO\AiExtractionResult;
use App\Domain\AI\Exceptions\AiProviderException;
use App\Domain\AI\ExtractionValidator;
use App\Domain\AI\RecordExtractionService;
use App\Enums\AiProcessingStatus;
use App\Enums\RecordSource;
use App\Enums\RecordStatus;
use App\Enums\UserRole;
use App\Jobs\ProcessImageJob;
use App\Models\AiProcessing;
use App\Models\Company;
use App\Models\Image;
use App\Models\Record;
use App\Models\User;
use Illuminate\Contracts\Queue\Job as QueueJobContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\Support\Concerns\AssertsHistoryEvents;
use Tests\TestCase;

class ProcessImageJobTest extends TestCase
{
    use AssertsHistoryEvents, RefreshDatabase;

    public function test_usable_extraction_is_persisted_for_human_review_without_confirmation(): void
    {
        Storage::fake('record_images');
        $company = Company::factory()->create(['name' => 'Example Co']);
        [$record, $image, $processing] = $this->aggregate();
        $extraction = $this->extraction(' example co ');
        $this->mock(AIService::class, function ($mock) use ($extraction): void {
            $mock->shouldReceive('extract')->once()->andReturn($this->makeResult($extraction));
        });

        (new ProcessImageJob($processing->id))->handle(
            app(AIService::class),
            app(ExtractionValidator::class),
            app(RecordExtractionService::class),
        );

        $fresh = $record->fresh()->load('details');
        $this->assertSame(RecordStatus::NEEDS_REVIEW, $fresh->status);
        $this->assertSame($company->id, $fresh->company_id);
        $this->assertSame([2026, 38, '2026-09-14', '2026-09-20'], [$fresh->year, $fresh->week, $fresh->week_start_date->toDateString(), $fresh->week_end_date->toDateString()]);
        $this->assertSame(['2.00', '200.00', '9800.00'], [$fresh->commission_percentage, $fresh->commission, $fresh->return_amount]);
        $this->assertSame([['affiliation' => 'AFF-123', 'bank' => 'LUUM', 'income' => '10000.00']], $fresh->details->map->only(['affiliation', 'bank', 'income'])->all());
        $this->assertSame(AiProcessingStatus::COMPLETED, $processing->fresh()->status);
        $this->assertSame($extraction, $processing->fresh()->result['normalized_extraction']);
        $this->assertSame([], $processing->fresh()->result['issues']);

        // The header fields live only in AIProcessing.result, never on the Record.
        $this->assertSame('18006', $processing->fresh()->result['normalized_extraction']['record']['document_number']['value']);
        $this->assertSame('2026-09-21', $processing->fresh()->result['normalized_extraction']['record']['completion_date']['value']);
        $this->assertArrayNotHasKey('document_number', $fresh->getAttributes());
        $this->assertArrayNotHasKey('completion_date', $fresh->getAttributes());
        $this->assertSame('private provider response', $processing->fresh()->result['raw_response']);
        $this->assertNoHistoryWritten();

        (new ProcessImageJob($processing->id))->handle(
            app(AIService::class),
            app(ExtractionValidator::class),
            app(RecordExtractionService::class),
        );
    }

    public function test_duplicate_job_after_completion_does_not_call_provider_or_overwrite_result(): void
    {
        Storage::fake('record_images');
        [$record, $image, $processing] = $this->aggregate();
        $extraction = $this->extraction('Example Co');
        $this->mock(AIService::class, function ($mock) use ($extraction): void {
            $mock->shouldReceive('extract')->once()->andReturn($this->makeResult($extraction));
        });

        $this->runJob($processing->id);
        $firstResult = $processing->fresh()->result;
        $firstCompletedAt = $processing->fresh()->completed_at;

        $this->runJob($processing->id);

        $this->assertSame(AiProcessingStatus::COMPLETED, $processing->fresh()->status);
        $this->assertSame(RecordStatus::NEEDS_REVIEW, $record->fresh()->status);
        $this->assertSame($firstResult, $processing->fresh()->result);
        $this->assertTrue($firstCompletedAt->equalTo($processing->fresh()->completed_at));
    }

    public function test_structural_failure_finishes_in_error_without_applying_details(): void
    {
        Storage::fake('record_images');
        [$record, $image, $processing] = $this->aggregate();
        $this->mock(AIService::class, function ($mock): void {
            $mock->shouldReceive('extract')->once()->andReturn($this->makeResult(null, '{invalid'));
        });

        (new ProcessImageJob($processing->id))->handle(
            app(AIService::class),
            app(ExtractionValidator::class),
            app(RecordExtractionService::class),
        );

        $this->assertSame(RecordStatus::ERROR, $record->fresh()->status);
        $this->assertSame(AiProcessingStatus::ERROR, $processing->fresh()->status);
        $this->assertDatabaseCount('record_details', 0);
        $this->assertNoHistoryWritten();
        $this->assertSame('private provider response', $processing->fresh()->result['raw_response']);
    }

    /**
     * SPEC 39 (F1): an unreadable image yields a well-formed extraction whose
     * values are all null, with one movement row. It is never usable on its own:
     * it stays in review with the gaps visible, and confirmation is blocked.
     */
    public function test_an_unreadable_extraction_with_null_values_stays_in_review_and_cannot_be_confirmed(): void
    {
        Storage::fake('record_images');
        [$record, $image, $processing] = $this->aggregate();
        $this->mock(AIService::class, function ($mock): void {
            $mock->shouldReceive('extract')->once()->andReturn($this->makeResult($this->unreadableExtraction(movements: 1)));
        });

        $this->runJob($processing->id);

        $fresh = $record->fresh();
        $this->assertSame(RecordStatus::NEEDS_REVIEW, $fresh->status);
        $this->assertNull($fresh->company_id);
        $this->assertNull($fresh->commission_percentage);
        $this->assertNull($fresh->commission);
        $this->assertNull($fresh->return_amount);
        $this->assertNull($fresh->year);
        $this->assertDatabaseCount('record_details', 1);
        $this->assertNull($fresh->details()->firstOrFail()->income);
        $this->assertNoHistoryWritten();
        $codes = array_column($processing->fresh()->result['issues'], 'code');
        $this->assertContains('MISSING_VALUE', $codes);
        $this->assertNotEmpty($codes);

        $editor = User::factory()->create(['role' => UserRole::EDITOR]);
        $this->actingAs($editor, 'web')
            ->postJson('/api/records/'.$record->id.'/confirm', [])
            ->assertStatus(409)
            ->assertJsonPath('code', 'RECORD_CONFIRMATION_BLOCKED');

        $this->assertSame(RecordStatus::NEEDS_REVIEW, $record->fresh()->status);
    }

    /**
     * SPEC 39 (F1): when the model returns no movements at all, the extraction
     * is structurally unusable. It ends in ERROR with a code only, not raw text.
     */
    public function test_an_unreadable_extraction_without_movements_ends_in_error_with_a_safe_code(): void
    {
        Storage::fake('record_images');
        [$record, $image, $processing] = $this->aggregate();
        $this->mock(AIService::class, function ($mock): void {
            $mock->shouldReceive('extract')->once()->andReturn($this->makeResult($this->unreadableExtraction(movements: 0)));
        });

        $this->runJob($processing->id);

        $this->assertSame(RecordStatus::ERROR, $record->fresh()->status);
        $this->assertSame(AiProcessingStatus::ERROR, $processing->fresh()->status);
        $this->assertSame('AI_EXTRACTION_INVALID_STRUCTURE', $processing->fresh()->error_message);
        $this->assertDatabaseCount('record_details', 0);
        $this->assertNotSame(RecordStatus::CONFIRMED, $record->fresh()->status);
        $this->assertNoHistoryWritten();
    }

    /**
     * @return array<string, mixed>
     */
    private function unreadableExtraction(int $movements): array
    {
        $nullField = ['value' => null, 'confidence' => 0];

        return [
            'record' => array_fill_keys([
                'company_name', 'document_number', 'completion_date', 'year', 'week',
                'week_start_date', 'week_end_date', 'commission_percentage',
            ], $nullField),
            'details' => array_fill(0, $movements, array_fill_keys(['affiliation', 'bank', 'income'], $nullField)),
            'source_totals' => array_fill_keys(['income', 'commission', 'return_amount'], $nullField),
        ];
    }

    public function test_four_unconvertible_numeric_values_still_persist_usable_fields(): void
    {
        Storage::fake('record_images');
        [$record, $image, $processing] = $this->aggregate();
        $extraction = $this->extraction('Example Co');
        $extraction['record']['commission_percentage']['value'] = '1,200';
        $extraction['source_totals']['income']['value'] = '1,200';
        $extraction['source_totals']['commission']['value'] = '1.200';
        $extraction['source_totals']['return_amount']['value'] = '1,200';
        $this->mock(AIService::class, function ($mock) use ($extraction): void {
            $mock->shouldReceive('extract')->once()->andReturn($this->makeResult($extraction));
        });

        $this->runJob($processing->id);

        $this->assertSame(RecordStatus::NEEDS_REVIEW, $record->fresh()->status);
        $this->assertSame(AiProcessingStatus::COMPLETED, $processing->fresh()->status);
        $this->assertSame(4, $processing->fresh()->result['unconvertible_numeric_count']);
        $this->assertSame('10000.00', $record->fresh()->details()->firstOrFail()->income);
    }

    public function test_an_extraction_without_percentage_leaves_the_totals_null_without_using_the_printed_commission(): void
    {
        Storage::fake('record_images');
        [$record, $image, $processing] = $this->aggregate();
        $extraction = $this->extraction('Example Co');
        $extraction['record']['commission_percentage'] = ['value' => null, 'confidence' => 0];
        $this->mock(AIService::class, function ($mock) use ($extraction): void {
            $mock->shouldReceive('extract')->once()->andReturn($this->makeResult($extraction));
        });

        $this->runJob($processing->id);

        $fresh = $record->fresh();
        $this->assertSame(RecordStatus::NEEDS_REVIEW, $fresh->status);
        $this->assertNull($fresh->commission_percentage);
        $this->assertNull($fresh->commission, 'The printed commission (200.00) is never a fallback.');
        $this->assertNull($fresh->return_amount);
        $this->assertSame('10000.00', $fresh->details()->firstOrFail()->income);
        $this->assertContains(
            ['path' => 'record.commission_percentage', 'code' => 'MISSING_VALUE'],
            array_map(static fn (array $issue): array => ['path' => $issue['path'], 'code' => $issue['code']], $processing->fresh()->result['issues']),
        );
    }

    public function test_a_printed_commission_different_from_the_calculated_one_is_a_discrepancy(): void
    {
        Storage::fake('record_images');
        [$record, $image, $processing] = $this->aggregate();
        $extraction = $this->extraction('Example Co');
        $extraction['source_totals']['commission']['value'] = '199.00';
        $extraction['source_totals']['return_amount']['value'] = '9801.00';
        $this->mock(AIService::class, function ($mock) use ($extraction): void {
            $mock->shouldReceive('extract')->once()->andReturn($this->makeResult($extraction));
        });

        $this->runJob($processing->id);

        $this->assertSame(['200.00', '9800.00'], [$record->fresh()->commission, $record->fresh()->return_amount]);
        $mismatches = array_values(array_filter(
            $processing->fresh()->result['issues'],
            static fn (array $issue): bool => $issue['code'] === 'SOURCE_TOTAL_MISMATCH',
        ));
        $this->assertSame(['source_totals.commission', 'source_totals.return_amount'], array_column($mismatches, 'path'));
    }

    public function test_five_unconvertible_numeric_values_fail_without_applying_any_detail(): void
    {
        Storage::fake('record_images');
        [$record, $image, $processing] = $this->aggregate();
        $extraction = $this->extraction('Example Co');
        $extraction['details'][0]['income']['value'] = '55.963.03';
        $extraction['record']['commission_percentage']['value'] = '1,200';
        $extraction['source_totals']['income']['value'] = '1,200';
        $extraction['source_totals']['commission']['value'] = '1.200';
        $extraction['source_totals']['return_amount']['value'] = '1,200';
        $this->mock(AIService::class, function ($mock) use ($extraction): void {
            $mock->shouldReceive('extract')->once()->andReturn($this->makeResult($extraction));
        });

        $this->runJob($processing->id);

        $this->assertSame(RecordStatus::ERROR, $record->fresh()->status);
        $this->assertSame(AiProcessingStatus::ERROR, $processing->fresh()->status);
        $this->assertSame(5, $processing->fresh()->result['unconvertible_numeric_count']);
        $this->assertSame(0, $record->fresh()->details()->count());
    }

    public function test_transient_failure_is_kept_for_retry_until_final_attempt(): void
    {
        Storage::fake('record_images');
        [$record, $image, $processing] = $this->aggregate();
        $service = Mockery::mock(AIService::class);
        $service->shouldReceive('extract')->once()->andThrow(new AiProviderException(
            'AI_PROVIDER_CONNECTION_FAILED',
            'The AI provider could not be reached or timed out.',
            true,
            promptVersion: 'v6',
        ));
        $this->app->instance(AIService::class, $service);

        try {
            (new ProcessImageJob($processing->id))->handle(
                app(AIService::class),
                app(ExtractionValidator::class),
                app(RecordExtractionService::class),
            );
            $this->fail('Transient failure must be retried by the queue.');
        } catch (AiProviderException $exception) {
            $this->assertTrue($exception->transient);
        }

        $this->assertSame(RecordStatus::PROCESSING, $record->fresh()->status);
        $this->assertSame(AiProcessingStatus::PROCESSING, $processing->fresh()->status);
        $this->assertSame('AI_PROVIDER_CONNECTION_FAILED', $processing->fresh()->error_message);
    }

    public function test_initial_cycle_stops_after_three_transient_provider_calls(): void
    {
        Storage::fake('record_images');
        [$record, $image, $processing] = $this->aggregate();
        $provider = Mockery::mock(AIService::class);
        $provider->shouldReceive('extract')->times(3)->andThrow(new AiProviderException(
            'AI_PROVIDER_SERVER_ERROR',
            'The AI provider returned a server error.',
            true,
            rawResponse: 'provider error body',
            promptVersion: 'v6',
            httpStatus: 503,
        ));
        $this->app->instance(AIService::class, $provider);

        foreach ([1, 2] as $attempt) {
            $queueJob = Mockery::mock(QueueJobContract::class);
            $queueJob->shouldReceive('attempts')->andReturn($attempt);
            $job = (new ProcessImageJob($processing->id))->setJob($queueJob);

            try {
                $job->handle(app(AIService::class), app(ExtractionValidator::class), app(RecordExtractionService::class));
                $this->fail('Transient provider errors before the final attempt should be retried.');
            } catch (AiProviderException $exception) {
                $this->assertTrue($exception->transient);
            }
        }

        $finalQueueJob = Mockery::mock(QueueJobContract::class);
        $finalQueueJob->shouldReceive('attempts')->andReturn(3);
        $finalJob = (new ProcessImageJob($processing->id))->setJob($finalQueueJob);
        $finalJob->handle(app(AIService::class), app(ExtractionValidator::class), app(RecordExtractionService::class));

        $this->assertSame(RecordStatus::ERROR, $record->fresh()->status);
        $this->assertSame(AiProcessingStatus::ERROR, $processing->fresh()->status);
        $this->assertSame('AI_PROVIDER_SERVER_ERROR', $processing->fresh()->error_message);
        $this->assertSame('provider error body', $processing->fresh()->result['raw_response']);
    }

    public function test_nontransient_provider_error_does_not_retry(): void
    {
        Storage::fake('record_images');
        [$record, $image, $processing] = $this->aggregate();
        $provider = Mockery::mock(AIService::class);
        $provider->shouldReceive('extract')->once()->andThrow(new AiProviderException(
            'AI_PROVIDER_REQUEST_REJECTED',
            'The AI provider rejected the extraction request.',
            false,
            httpStatus: 404,
        ));
        $this->app->instance(AIService::class, $provider);

        $this->runJob($processing->id);

        $this->assertSame(RecordStatus::ERROR, $record->fresh()->status);
        $this->assertSame(AiProcessingStatus::ERROR, $processing->fresh()->status);
        $this->assertSame('AI_PROVIDER_REQUEST_REJECTED', $processing->fresh()->error_message);
    }

    /** @return array{0: Record, 1: Image, 2: AiProcessing} */
    private function aggregate(): array
    {
        $record = Record::factory()->create([
            'company_id' => null,
            'source' => RecordSource::IMAGE,
            'status' => RecordStatus::PENDING,
            'year' => null,
            'week' => null,
            'week_start_date' => null,
            'week_end_date' => null,
        ]);
        Storage::disk('record_images')->put('image.png', 'image-bytes');
        $image = Image::factory()->for($record)->create(['file_path' => 'image.png']);
        $processing = AiProcessing::factory()->for($image)->create([
            'status' => AiProcessingStatus::PENDING,
            'result' => null,
            'error_message' => null,
            'started_at' => null,
            'completed_at' => null,
        ]);

        return [$record, $image, $processing];
    }

    private function makeResult(?array $extraction, ?string $responseText = null): AiExtractionResult
    {
        $responseText ??= json_encode($extraction, JSON_THROW_ON_ERROR);

        return new AiExtractionResult('ollama', 'qwen2.5vl:3b', 'v6', 'private provider response', $responseText, $extraction);
    }

    private function runJob(int $processingId): void
    {
        (new ProcessImageJob($processingId))->handle(
            app(AIService::class),
            app(ExtractionValidator::class),
            app(RecordExtractionService::class),
        );
    }

    /**
     * A complete v6 extraction whose values are already canonical, so the
     * normalized result equals the provider result.
     *
     * @return array<string, mixed>
     */
    private function extraction(string $companyName): array
    {
        return [
            'record' => [
                'company_name' => ['value' => $companyName, 'confidence' => 0.95],
                'document_number' => ['value' => '18006', 'confidence' => 0.95],
                'completion_date' => ['value' => '2026-09-21', 'confidence' => 0.95],
                'year' => ['value' => 2026, 'confidence' => 0.95],
                'week' => ['value' => 38, 'confidence' => 0.95],
                'week_start_date' => ['value' => '2026-09-14', 'confidence' => 0.95],
                'week_end_date' => ['value' => '2026-09-20', 'confidence' => 0.95],
                'commission_percentage' => ['value' => '2.00', 'confidence' => 0.95],
            ],
            'details' => [[
                'affiliation' => ['value' => 'AFF-123', 'confidence' => 0.95],
                'bank' => ['value' => 'LUUM', 'confidence' => 0.95],
                'income' => ['value' => '10000.00', 'confidence' => 0.95],
            ]],
            'source_totals' => [
                'income' => ['value' => '10000.00', 'confidence' => 0.95],
                'commission' => ['value' => '200.00', 'confidence' => 0.95],
                'return_amount' => ['value' => '9800.00', 'confidence' => 0.95],
            ],
        ];
    }
}
