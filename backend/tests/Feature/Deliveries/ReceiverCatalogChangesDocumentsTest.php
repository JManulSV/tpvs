<?php

namespace Tests\Feature\Deliveries;

use App\Domain\Documents\DeliveryDocumentBuilder;
use App\Domain\Documents\ReportWorkbookBuilder;
use App\Domain\Reports\ReportFilters;
use App\Enums\UserRole;
use App\Models\CompanyReceiver;
use App\Models\Delivery;
use App\Models\Record;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\Support\Concerns\BuildsDeliveryPayloads;
use Tests\TestCase;
use ZipArchive;

/**
 * SPEC 41: editing or deleting a company receiver must not change the saved
 * received_by_name of a delivery, nor the Word receipt or the Excel report built from it.
 */
class ReceiverCatalogChangesDocumentsTest extends TestCase
{
    use BuildsDeliveryPayloads, RefreshDatabase;

    /** @var list<string> */
    private array $cleanup = [];

    protected function tearDown(): void
    {
        foreach ($this->cleanup as $path) {
            @unlink($path);
        }

        parent::tearDown();
    }

    public function test_editing_a_receiver_changes_neither_the_delivery_nor_the_word_nor_the_excel(): void
    {
        [$record, $receiver, $delivery] = $this->savedDeliveryWithCatalogReceiver();
        $before = $this->documents($delivery, $record->year);

        $this->actingAs($this->editor(), 'web')
            ->putJson('/api/companies/'.$record->company_id.'/receivers/'.$receiver->getKey(), [
                'name' => 'Persona renombrada',
            ])
            ->assertOk();

        $this->assertDocumentsUnchanged($before, $delivery, $record->year);
    }

    public function test_deleting_a_receiver_changes_neither_the_delivery_nor_the_word_nor_the_excel(): void
    {
        [$record, $receiver, $delivery] = $this->savedDeliveryWithCatalogReceiver();
        $before = $this->documents($delivery, $record->year);

        $this->actingAs($this->editor(), 'web')
            ->deleteJson('/api/companies/'.$record->company_id.'/receivers/'.$receiver->getKey())
            ->assertNoContent();

        $this->assertDatabaseMissing('company_receivers', ['id' => $receiver->getKey()]);
        $this->assertDocumentsUnchanged($before, $delivery, $record->year);
    }

    /**
     * @return array{0: Record, 1: CompanyReceiver, 2: Delivery}
     */
    private function savedDeliveryWithCatalogReceiver(): array
    {
        $record = $this->createRecordWithReturn('9800.00');
        $receiver = CompanyReceiver::query()
            ->where('company_id', $record->company_id)
            ->where('name', 'Juan Perez')
            ->sole();

        $this->actingAs($this->editor(), 'web')
            ->putJson('/api/records/'.$record->getKey().'/delivery', $this->validPayload(['received_by_name' => 'Juan Perez']))
            ->assertOk();

        $delivery = Delivery::query()->where('record_id', $record->getKey())->sole();

        // Guard against a vacuous comparison: the name must really be in both outputs.
        $this->assertSame('Juan Perez', $delivery->received_by_name);

        return [$record, $receiver, $delivery];
    }

    /**
     * @return array{word: string, excel: list<array<int, array<int, mixed>>>, excelTitles: list<string>}
     */
    private function documents(Delivery $delivery, int $year): array
    {
        $word = $this->wordText($this->buildWord($delivery));
        $this->assertStringContainsString('JUAN PEREZ', $word);

        $workbook = $this->excel($year);
        $excel = $this->excelText($workbook);
        $this->assertStringContainsString('Juan Perez', $excel);

        return [
            'word' => $word,
            'excel' => array_map(static fn ($sheet) => $sheet->toArray(), $workbook->getAllSheets()),
            'excelTitles' => array_map(static fn ($sheet) => $sheet->getTitle(), $workbook->getAllSheets()),
        ];
    }

    /**
     * @param  array{word: string, excel: list<array<int, array<int, mixed>>>, excelTitles: list<string>}  $before
     */
    private function assertDocumentsUnchanged(array $before, Delivery $delivery, int $year): void
    {
        $this->assertSame('Juan Perez', $delivery->fresh()->received_by_name);

        $after = $this->documents($delivery->fresh(), $year);

        $this->assertSame($before['word'], $after['word'], 'The Word receipt changed.');
        $this->assertSame($before['excelTitles'], $after['excelTitles'], 'The Excel sheets changed.');
        $this->assertSame($before['excel'], $after['excel'], 'The Excel report changed.');
    }

    private function buildWord(Delivery $delivery): string
    {
        $path = $this->app->make(DeliveryDocumentBuilder::class)->build(
            $delivery,
            $this->image(),
            '9800.00',
            false,
        );
        $this->cleanup[] = $path;

        return $path;
    }

    private function excel(int $year): Spreadsheet
    {
        $path = $this->app->make(ReportWorkbookBuilder::class)->build(new ReportFilters($year));
        $this->cleanup[] = $path;

        return IOFactory::load($path);
    }

    /** Text of the document body and its footers, without the package's timestamps. */
    private function wordText(string $path): string
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path) === true);

        $text = '';
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if ($name === 'word/document.xml' || preg_match('#^word/footer\d*\.xml$#', $name)) {
                $xml = (string) $zip->getFromIndex($i);
                $text .= html_entity_decode(strip_tags(preg_replace('/<\/w:p>/', "\n", $xml)), ENT_QUOTES | ENT_XML1);
            }
        }
        $zip->close();

        return $text;
    }

    private function excelText(Spreadsheet $spreadsheet): string
    {
        $values = [];
        foreach ($spreadsheet->getAllSheets() as $sheet) {
            foreach ($sheet->toArray() as $row) {
                $values[] = implode('|', array_map(static fn ($value) => (string) $value, $row));
            }
        }

        return implode("\n", $values);
    }

    private function image(): string
    {
        $canvas = imagecreatetruecolor(320, 200);
        imagefilledrectangle($canvas, 0, 0, 320, 200, imagecolorallocate($canvas, 40, 120, 200));

        $path = tempnam(sys_get_temp_dir(), 'receiver-image-').'.jpeg';
        imagejpeg($canvas, $path);
        imagedestroy($canvas);
        $this->cleanup[] = $path;

        return $path;
    }

    private function editor(): User
    {
        return User::factory()->create(['role' => UserRole::EDITOR]);
    }
}
