<?php

namespace Tests\Feature;

use App\Enums\AiProcessingStatus;
use App\Enums\HistoryAction;
use App\Enums\RecordStatus;
use App\Enums\UserRole;
use App\Models\CompanyReceiver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Support\Concerns\CreatesUsers;
use Tests\TestCase;
use ZipArchive;

/**
 * SPEC 38: the whole MVP journey through the HTTP API, as an EDITOR.
 *
 * Image upload -> AI (Ollama faked at the HTTP level) -> review -> confirm
 *   -> prepare delivery -> Word -> reports -> Excel -> reopen.
 *
 * The extraction mirrors test-images/nuevo-formato.png: income 236741.30 at a
 * 6.5% global commission (15388.18), return 221353.12. The AI misreads the
 * second movement (86714.30 instead of 86741.30) and the human corrects it.
 */
class EndToEndJourneyTest extends TestCase
{
    use CreatesUsers;
    use RefreshDatabase;

    private const OLLAMA_URL = 'http://ollama.test:11434';

    private const COMPANY = 'Integración Punta a Punta';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('record_images');
        config([
            'ai.ollama.url' => self::OLLAMA_URL,
            'ai.ollama.model' => 'qwen2.5vl:3b',
            'ai.ollama.timeout' => 300,
        ]);

        // Any outgoing request other than the faked Ollama call fails the test.
        Http::preventStrayRequests();
        Http::fake([
            'ollama.test:11434/api/chat' => Http::response(json_encode([
                'model' => 'qwen2.5vl:3b',
                'message' => ['content' => json_encode($this->extraction(), JSON_THROW_ON_ERROR)],
                'done' => true,
            ], JSON_THROW_ON_ERROR), 200),
        ]);
    }

    public function test_an_image_travels_from_upload_to_word_reports_and_excel(): void
    {
        $this->actingAs($this->user(UserRole::EDITOR), 'web');

        // 1. The company exists, so the AI's company name can be matched.
        $companyId = $this->postJson('/api/companies', ['name' => self::COMPANY])
            ->assertCreated()
            ->json('data.id');

        // SPEC 41: the delivery's received_by_name must be one of the company's receivers.
        CompanyReceiver::factory()->create(['company_id' => $companyId, 'name' => 'Juan Perez']);

        // 2. Upload: the sync queue runs ProcessImageJob, which calls Ollama once.
        $recordId = $this->post('/api/records/from-image', ['image' => $this->pngUpload()], ['Accept' => 'application/json'])
            ->assertStatus(202)
            ->json('data.id');

        Http::assertSentCount(1);
        Http::assertSent(fn (ClientRequest $request): bool => $request->url() === self::OLLAMA_URL.'/api/chat');

        $record = $this->getJson('/api/records/'.$recordId)->assertOk()->json('data');
        $this->assertSame(RecordStatus::NEEDS_REVIEW->value, $record['status']);
        $this->assertSame($companyId, $record['company']['id']);
        $this->assertSame([2026, 38, '2026-09-14', '2026-09-20', '6.50'], [
            $record['year'], $record['week'], $record['week_start_date'], $record['week_end_date'], $record['commission_percentage'],
        ]);
        $this->assertSame(
            [['AFF-1001', 'LUUM', '150000.00'], ['AFF-1002', 'LUUM', '86714.30']],
            array_map(static fn (array $detail): array => [$detail['affiliation'], $detail['bank'], $detail['income']], $record['details']),
        );
        $this->assertSame(AiProcessingStatus::COMPLETED->value, $record['ai_processing']['status']);
        // The misread movement no longer adds up to the printed totals, so the review flags it.
        $this->assertContains('source_totals.income', array_column($record['ai_processing']['issues'], 'path'));

        // 3. Not confirmed yet: the monthly report and the Excel leave it out.
        $this->assertRecordNotReported($recordId);

        // 4. The human corrects the misread movement before confirming.
        $this->putJson('/api/records/'.$recordId, $this->recordPayload($companyId, '86741.30'))
            ->assertOk()
            ->assertJsonPath('data.status', RecordStatus::NEEDS_REVIEW->value);

        $record = $this->getJson('/api/records/'.$recordId)->assertOk()->json('data');
        $this->assertSame(['236741.30', '15388.18', '221353.12'], [$record['income_total'], $record['commission_total'], $record['return_total']]);

        // 5. Only a human EDITOR confirms.
        $this->postJson('/api/records/'.$recordId.'/confirm')
            ->assertOk()
            ->assertJsonPath('data.status', RecordStatus::CONFIRMED->value);

        // 6. Delivery: 20000.00 of the return in cash at 2% (400.00), so 19600.00 in cash and 201353.12 by transfer.
        $delivery = $this->putJson('/api/records/'.$recordId.'/delivery', [
            'delivery_date' => '2026-09-21',
            'delivered_by_name' => 'Maria Lopez',
            'received_by_name' => 'Juan Perez',
            'requested_cash_amount' => '20000.00',
            'cash_commission_percentage' => '2.00',
            'denominations' => [
                ['value' => '1000.00', 'quantity' => 19],
                ['value' => '500.00', 'quantity' => 1],
                ['value' => '100.00', 'quantity' => 1],
            ],
        ])->assertOk()->json('data');

        $this->assertSame(['221353.12', false, '201353.12', '400.00', '19600.00'], [
            $delivery['prepared_return_amount'], $delivery['is_stale'], $delivery['transfer_amount'], $delivery['cash_commission'], $delivery['cash_amount'],
        ]);

        // 7. Word: the receipt prints who delivers and the amounts the API returned. It does not name the company (SPEC 32, 34).
        $docx = $this->post('/api/deliveries/'.$delivery['id'].'/document', [
            'document_return_amount' => $delivery['cash_amount'],
            'customer_will_give_change' => false,
        ], ['Accept' => 'application/json'])->assertOk();

        $text = $this->documentText($docx->streamedContent());
        $this->assertStringContainsString('MARIA LOPEZ', $text);
        $this->assertStringContainsString($this->money($delivery['cash_amount']), $text);
        $this->assertStringContainsString($this->money($delivery['transfer_amount']), $text);

        // 8. Confirmed: the report and the Excel show it with the record's own totals.
        $report = $this->getJson('/api/reports?year=2026&month=9')->assertOk()->json('data');
        $this->assertSame([$recordId], array_column($report['records'], 'id'));
        $this->assertSame(
            [$record['income_total'], $record['commission_total'], $record['return_total']],
            [$report['records'][0]['income_total'], $report['records'][0]['commission_total'], $report['records'][0]['return_total']],
        );
        $this->assertSame('2026-09-21', $report['records'][0]['delivery_date']);

        $cells = $this->workbookValues($this->get('/api/documents/excel?year=2026&month=9')->assertOk());
        $this->assertContains(self::COMPANY, $cells);
        foreach ([$record['income_total'], $record['commission_total'], $record['return_total']] as $amount) {
            $this->assertContains((float) $amount, $cells, 'Excel is missing '.$amount);
        }

        // 9. Editing the confirmed record reopens it and takes it out of the reports.
        $this->putJson('/api/records/'.$recordId, $this->recordPayload($companyId, '86741.00'))
            ->assertOk()
            ->assertJsonPath('data.status', RecordStatus::NEEDS_REVIEW->value);

        $this->assertRecordNotReported($recordId);

        // 10. History tells the journey in order, newest first.
        $actions = array_column($this->getJson('/api/records/'.$recordId.'/history?per_page=50')->assertOk()->json('data'), 'action');
        $this->assertSame([
            HistoryAction::RECORD_REOPENED->value,
            HistoryAction::DOCUMENT_GENERATED->value,
            HistoryAction::DELIVERY_CREATED->value,
            HistoryAction::RECORD_CONFIRMED->value,
            // The first edit of a never-confirmed record is a review, not a correction (UpdateRecord).
            HistoryAction::RECORD_REVIEWED->value,
            HistoryAction::RECORD_CREATED->value,
        ], $actions);
    }

    private function assertRecordNotReported(int $recordId): void
    {
        $report = $this->getJson('/api/reports?year=2026&month=9')->assertOk()->json('data');
        $this->assertNotContains($recordId, array_column($report['records'], 'id'));
        $this->assertSame(0, $report['totals']['records_count']);

        $cells = $this->workbookValues($this->get('/api/documents/excel?year=2026&month=9')->assertOk());
        $this->assertNotContains(self::COMPANY, $cells);
    }

    /**
     * @return array<string, mixed>
     */
    private function recordPayload(int $companyId, string $secondIncome): array
    {
        return [
            'company_id' => $companyId,
            'year' => 2026,
            'week' => 38,
            'week_start_date' => '2026-09-14',
            'week_end_date' => '2026-09-20',
            'commission_percentage' => '6.50',
            'details' => [
                ['affiliation' => 'AFF-1001', 'bank' => 'LUUM', 'income' => '150000.00'],
                ['affiliation' => 'AFF-1002', 'bank' => 'LUUM', 'income' => $secondIncome],
            ],
        ];
    }

    /**
     * The model's JSON in the v6 format, as Ollama returns it in message.content.
     *
     * @return array<string, mixed>
     */
    private function extraction(): array
    {
        $field = static fn (mixed $value): array => ['value' => $value, 'confidence' => 0.95];

        return [
            'record' => [
                'company_name' => $field(self::COMPANY),
                'document_number' => $field('18006'),
                'completion_date' => $field('2026-09-21'),
                'year' => $field(2026),
                'week' => $field(38),
                'week_start_date' => $field('2026-09-14'),
                'week_end_date' => $field('2026-09-20'),
                'commission_percentage' => $field('6.50'),
            ],
            'details' => [
                ['affiliation' => $field('AFF-1001'), 'bank' => $field('LUUM'), 'income' => $field('150000.00')],
                ['affiliation' => $field('AFF-1002'), 'bank' => $field('LUUM'), 'income' => $field('86714.30')],
            ],
            'source_totals' => [
                'income' => $field('236741.30'),
                'commission' => $field('15388.18'),
                'return_amount' => $field('221353.12'),
            ],
        ];
    }

    /** A real PNG large enough to embed in the Word document. */
    private function pngUpload(): UploadedFile
    {
        $canvas = imagecreatetruecolor(320, 200);
        ob_start();
        imagepng($canvas);

        return UploadedFile::fake()->createWithContent('nuevo-formato.png', (string) ob_get_clean());
    }

    /** "19600.00" => "$19,600.00", as the Word document prints amounts. */
    private function money(string $amount): string
    {
        [$whole, $fraction] = explode('.', $amount);

        return '$'.number_format((int) $whole).'.'.$fraction;
    }

    private function documentText(string $docx): string
    {
        $path = tempnam(sys_get_temp_dir(), 'test-docx-');
        file_put_contents($path, $docx);

        try {
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($path) === true, 'The response must be a valid docx file.');
            $xml = $zip->getFromName('word/document.xml');
            $zip->close();
        } finally {
            @unlink($path);
        }

        return html_entity_decode(strip_tags(preg_replace('/<\/w:p>/', "\n", $xml)), ENT_QUOTES | ENT_XML1);
    }

    /**
     * Every non-empty cell value of every sheet of the downloaded workbook.
     *
     * @return list<mixed>
     */
    private function workbookValues(TestResponse $response): array
    {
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
}
