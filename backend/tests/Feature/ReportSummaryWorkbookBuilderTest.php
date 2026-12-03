<?php

namespace Tests\Feature;

use App\Domain\Documents\ReportSummaryWorkbookBuilder;
use App\Domain\Reports\ReportFilters;
use App\Domain\Reports\ReportQuery;
use App\Enums\RecordStatus;
use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use RuntimeException;
use Tests\Support\Concerns\CreatesConfirmedRecords;
use Tests\TestCase;

class ReportSummaryWorkbookBuilderTest extends TestCase
{
    use CreatesConfirmedRecords, RefreshDatabase;

    private const ACCOUNTING = '_-"$"* #,##0.00_-;\-"$"* #,##0.00_-;_-"$"* "-"??_-;_-@_-';

    /** @var list<string> */
    private array $cleanup = [];

    protected function tearDown(): void
    {
        foreach ($this->cleanup as $path) {
            @unlink($path);
        }

        parent::tearDown();
    }

    public function test_the_workbook_has_a_single_sheet_named_reporte(): void
    {
        $this->eaglers();

        $this->assertSame(['Reporte'], $this->workbook(new ReportFilters(2026))->getSheetNames());
    }

    public function test_the_spec_example_is_reproduced_cell_by_cell(): void
    {
        $this->eaglers();

        $sheet = $this->sheet(new ReportFilters(2026));

        $this->assertSame(['EAGLERS', null, null, null, null], $this->row($sheet, 1));
        $this->assertSame([null, 'INGRESO', '% COMISIÓN', 'COMISIÓN', 'RETORNO'], $this->row($sheet, 2));
        $this->assertSame([null, null, null, null, null], $this->row($sheet, 3));
        $this->assertSame(['26 DE OCTUBRE AL 01 DE NOVIEMBRE', 25829.97, 0.08, 2066.40, 23763.57], $this->row($sheet, 4));
        $this->assertSame(['02 AL 08 DE NOVIEMBRE', 37121.16, 0.08, 2969.69, 34151.47], $this->row($sheet, 5));
        $this->assertSame([null, null, null, null, null], $this->row($sheet, 6));
        $this->assertSame(['TOTAL', 62951.13, null, 5036.09, 57915.04], $this->row($sheet, 7));
        $this->assertSame([null, null, null, null, null], $this->row($sheet, 8));
        $this->assertSame(['TOTAL GLOBAL', 62951.13, null, 5036.09, 57915.04], $this->row($sheet, 9));
        $this->assertSame(9, $sheet->getHighestRow());

        foreach (['B4', 'D4', 'E4', 'B5', 'D5', 'E5', 'B7', 'D7', 'E7', 'B9', 'D9', 'E9'] as $coordinate) {
            $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell($coordinate)->getDataType(), $coordinate);
            $this->assertSame(self::ACCOUNTING, $this->format($sheet, $coordinate), $coordinate);
        }
        foreach (['C4', 'C5'] as $coordinate) {
            $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell($coordinate)->getDataType(), $coordinate);
            $this->assertSame('0.00%', $this->format($sheet, $coordinate), $coordinate);
        }
        foreach (['B2', 'C2', 'D2', 'E2'] as $coordinate) {
            $this->assertSame(Alignment::HORIZONTAL_CENTER, $sheet->getStyle($coordinate)->getAlignment()->getHorizontal(), $coordinate);
        }
        foreach (['B7', 'D7', 'E7', 'A9'] as $coordinate) {
            $this->assertTrue($sheet->getStyle($coordinate)->getFont()->getBold(), $coordinate);
        }
    }

    public function test_no_cell_holds_a_formula(): void
    {
        $this->eaglers();
        $this->record(Company::factory()->create(['name' => '=HYPERLINK("http://x","Acme")']), [], ['10.00']);

        $sheet = $this->sheet(new ReportFilters(2026));

        foreach ($sheet->getRowIterator() as $row) {
            foreach ($row->getCellIterator('A', 'E') as $cell) {
                $this->assertNotSame(DataType::TYPE_FORMULA, $cell->getDataType(), $cell->getCoordinate());
            }
        }
    }

    public function test_two_companies_are_ordered_by_name_with_one_empty_row_between_blocks(): void
    {
        $zeta = Company::factory()->create(['name' => 'Zeta']);
        $acme = Company::factory()->create(['name' => 'Acme']);
        $this->record($zeta, [], ['300.00']);
        $this->record($acme, [], ['100.00']);
        $this->record($acme, ['week' => 39, 'week_start_date' => '2026-09-14', 'week_end_date' => '2026-09-20'], ['200.00']);
        $filters = new ReportFilters(2026);

        $sheet = $this->sheet($filters);
        $companies = collect($this->app->make(ReportQuery::class)->companies($filters))->keyBy('company.name');

        $this->assertSame('Acme', $sheet->getCell('A1')->getValue());
        $this->assertSame('TOTAL', $sheet->getCell('A7')->getValue());
        $this->assertSame([null, null, null, null, null], $this->row($sheet, 8));
        $this->assertSame('Zeta', $sheet->getCell('A9')->getValue());
        $this->assertSame('TOTAL', $sheet->getCell('A14')->getValue());
        $this->assertSame('TOTAL GLOBAL', $sheet->getCell('A16')->getValue());

        foreach (['Acme' => 7, 'Zeta' => 14] as $name => $totalRow) {
            $this->assertSame([
                'TOTAL',
                (float) $companies[$name]['income_total'],
                null,
                (float) $companies[$name]['commission_total'],
                (float) $companies[$name]['return_total'],
            ], $this->row($sheet, $totalRow), $name);
        }
    }

    /**
     * Every block TOTAL equals the sum of its rows in B, D, and E, and
     * TOTAL GLOBAL equals the sum of the block totals. The incomes are chosen
     * so that rounding the commission once per record (what Laravel stores)
     * and once over the summed income give different cents.
     */
    public function test_totals_equal_the_sum_of_their_rows_to_the_cent(): void
    {
        $acme = Company::factory()->create(['name' => 'Acme']);
        $zeta = Company::factory()->create(['name' => 'Zeta']);
        // 0.10 at 5% is 0.005 → 0.01 per record: three rows add 0.03, while 5% of 0.30 would round to 0.02.
        foreach ([36, 37, 38] as $week) {
            $this->record($acme, ['commission_percentage' => '5.00', 'week' => $week], ['0.10']);
        }
        $this->record($acme, ['commission_percentage' => '6.50', 'week' => 39], ['25829.97', '0.05']);
        $this->record($zeta, ['commission_percentage' => '8.00'], ['37121.16']);
        $this->record($zeta, ['commission_percentage' => '8.00'], ['31398.68', '0.01']);
        $this->record($zeta, ['commission_percentage' => '0.00', 'week' => 40], ['999.99']);

        $sheet = $this->sheet(new ReportFilters(2026));
        $blocks = $this->blocks($sheet);

        $this->assertSame(['Acme', 'Zeta'], array_keys($blocks));
        $this->assertSame([4, 3], array_map(static fn (array $block): int => count($block['rows']), array_values($blocks)));
        foreach (array_slice($blocks['Acme']['rows'], 0, 3) as $row) {
            $this->assertSame(1, $this->cents($sheet->getCell('D'.$row)->getValue()), "Acme row {$row}: 0.005 rounds half-up to 0.01");
        }

        $global = ['B' => 0, 'D' => 0, 'E' => 0];
        foreach ($blocks as $name => $block) {
            foreach (['B', 'D', 'E'] as $column) {
                $rows = array_sum(array_map(fn (int $row): int => $this->cents($sheet->getCell($column.$row)->getValue()), $block['rows']));
                $total = $this->cents($sheet->getCell($column.$block['total'])->getValue());

                $this->assertSame($rows, $total, "{$name} {$column}");
                $global[$column] += $total;
            }
            $this->assertNull($sheet->getCell('C'.$block['total'])->getValue(), "{$name} C");

            foreach ($block['rows'] as $row) {
                $this->assertSame(
                    $this->cents($sheet->getCell('B'.$row)->getValue()) - $this->cents($sheet->getCell('D'.$row)->getValue()),
                    $this->cents($sheet->getCell('E'.$row)->getValue()),
                    "{$name} row {$row}: RETORNO = INGRESO - COMISIÓN",
                );
            }
        }

        $last = $sheet->getHighestRow();
        $this->assertSame('TOTAL GLOBAL', $sheet->getCell('A'.$last)->getValue());
        foreach (['B', 'D', 'E'] as $column) {
            $this->assertSame($global[$column], $this->cents($sheet->getCell($column.$last)->getValue()), "TOTAL GLOBAL {$column}");
        }
    }

    public function test_two_records_of_one_company_and_week_are_two_rows_with_the_same_label(): void
    {
        $company = Company::factory()->create(['name' => 'Acme']);
        $this->record($company, [], ['100.00']);
        $this->record($company, [], ['250.00']);

        $sheet = $this->sheet(new ReportFilters(2026));

        $this->assertSame(['07 AL 13 DE SEPTIEMBRE', 100.0, 0.1, 10.0, 90.0], $this->row($sheet, 4));
        $this->assertSame(['07 AL 13 DE SEPTIEMBRE', 250.0, 0.1, 25.0, 225.0], $this->row($sheet, 5));
        $this->assertSame(['TOTAL', 350.0, null, 35.0, 315.0], $this->row($sheet, 7));
    }

    public function test_each_row_keeps_its_own_commission_percentage(): void
    {
        $company = Company::factory()->create(['name' => 'Acme']);
        $this->record($company, ['commission_percentage' => '8.00'], ['1000.00']);
        $this->record($company, [
            'commission_percentage' => '6.50',
            'week' => 39,
            'week_start_date' => '2026-09-14',
            'week_end_date' => '2026-09-20',
        ], ['1000.00']);

        $sheet = $this->sheet(new ReportFilters(2026));

        $this->assertSame([0.08, 80.0, 920.0], [$sheet->getCell('C4')->getValue(), $sheet->getCell('D4')->getValue(), $sheet->getCell('E4')->getValue()]);
        $this->assertSame([0.065, 65.0, 935.0], [$sheet->getCell('C5')->getValue(), $sheet->getCell('D5')->getValue(), $sheet->getCell('E5')->getValue()]);
    }

    public function test_the_global_total_equals_the_report_totals(): void
    {
        $this->eaglers();
        $this->record(Company::factory()->create(['name' => 'Big Toro']), ['commission_percentage' => '6.50'], ['8628.10', '0.05']);
        $filters = new ReportFilters(2026);

        $sheet = $this->sheet($filters);
        $totals = $this->app->make(ReportQuery::class)->totals($filters);
        $last = $sheet->getHighestRow();

        $this->assertSame([
            'TOTAL GLOBAL',
            (float) $totals['income_total'],
            null,
            (float) $totals['commission_total'],
            (float) $totals['return_total'],
        ], $this->row($sheet, $last));
    }

    public function test_an_empty_result_has_only_a_zero_global_total(): void
    {
        $this->eaglers();

        $sheet = $this->sheet(new ReportFilters(1999));

        $this->assertSame(1, $sheet->getHighestRow());
        $this->assertSame(['TOTAL GLOBAL', 0.0, null, 0.0, 0.0], $this->row($sheet, 1));
        $this->assertSame(self::ACCOUNTING, $this->format($sheet, 'B1'));
    }

    public function test_styles_follow_the_template(): void
    {
        $this->eaglers();

        $sheet = $this->sheet(new ReportFilters(2026));

        $name = $sheet->getStyle('A1');
        $this->assertTrue($name->getFont()->getBold());
        $this->assertSame(Fill::FILL_SOLID, $name->getFill()->getFillType());
        $this->assertSame('9DC3E6', $name->getFill()->getStartColor()->getRGB());
        foreach (['top', 'right', 'bottom', 'left'] as $side) {
            $this->assertSame(Border::BORDER_MEDIUM, $this->border($sheet, 'A1', $side), "A1 {$side}");
        }

        // Block outline A1:E7.
        foreach (['B1', 'C1', 'D1', 'E1'] as $coordinate) {
            $this->assertSame(Border::BORDER_MEDIUM, $this->border($sheet, $coordinate, 'top'), $coordinate);
        }
        foreach (range(1, 7) as $row) {
            $this->assertSame(Border::BORDER_MEDIUM, $this->border($sheet, 'A'.$row, 'left'), "A{$row}");
            $this->assertSame(Border::BORDER_MEDIUM, $this->border($sheet, 'E'.$row, 'right'), "E{$row}");
        }
        foreach (['A7', 'B7', 'C7', 'D7', 'E7'] as $coordinate) {
            $this->assertSame(Border::BORDER_MEDIUM, $this->border($sheet, $coordinate, 'bottom'), $coordinate);
        }
        // No inner borders, and none on the global total.
        $this->assertSame(Border::BORDER_NONE, $this->border($sheet, 'C4', 'left'));
        $this->assertSame(Border::BORDER_NONE, $this->border($sheet, 'C4', 'bottom'));
        $this->assertSame(Border::BORDER_NONE, $this->border($sheet, 'A9', 'left'));

        $this->assertSame('Calibri', $sheet->getStyle('B4')->getFont()->getName());
        $this->assertEquals(11, $sheet->getStyle('B4')->getFont()->getSize());
        $this->assertTrue($sheet->getStyle('A4')->getAlignment()->getWrapText());
        $this->assertSame(Alignment::VERTICAL_CENTER, $sheet->getStyle('A4')->getAlignment()->getVertical());
        $this->assertEqualsWithDelta(21.44, $sheet->getColumnDimension('A')->getWidth(), 0.01);
        foreach (['B', 'C', 'D', 'E'] as $column) {
            $this->assertEqualsWithDelta(12.66, $sheet->getColumnDimension($column)->getWidth(), 0.01, $column);
        }
    }

    public function test_row_height_grows_with_the_lines_of_the_week_label(): void
    {
        $company = Company::factory()->create(['name' => 'Acme']);
        $this->record($company, ['week' => 45, 'week_start_date' => '2026-11-02', 'week_end_date' => '2026-11-08'], ['1.00']);
        $this->record($company, ['week' => 53, 'week_start_date' => '2026-12-28', 'week_end_date' => '2027-01-03'], ['1.00']);

        $sheet = $this->sheet(new ReportFilters(2026));

        $this->assertSame('28 DE DICIEMBRE DE 2026 AL 03 DE ENERO DE 2027', $sheet->getCell('A5')->getValue());
        $this->assertGreaterThan(
            $sheet->getRowDimension(4)->getRowHeight(),
            $sheet->getRowDimension(5)->getRowHeight(),
        );
        $this->assertEqualsWithDelta(0, fmod($sheet->getRowDimension(5)->getRowHeight(), 14.4), 0.001);
    }

    public function test_only_confirmed_records_are_included(): void
    {
        $company = Company::factory()->create(['name' => 'Acme']);
        $this->record($company, [], ['100.00']);
        $this->record($company, ['status' => RecordStatus::NEEDS_REVIEW], ['9999.00']);

        $sheet = $this->sheet(new ReportFilters(2026));

        $this->assertSame(100.0, $sheet->getCell('B4')->getValue());
        $this->assertSame('TOTAL', $sheet->getCell('A6')->getValue());
        $this->assertSame(100.0, $sheet->getCell('B6')->getValue());
        $this->assertSame(100.0, $sheet->getCell('B8')->getValue());
    }

    public function test_a_failure_leaves_no_temporary_workbook(): void
    {
        $before = glob(sys_get_temp_dir().'/tpvs-report-*') ?: [];
        $this->partialMock(ReportQuery::class, static function ($mock): void {
            $mock->shouldReceive('totals')->andThrow(new RuntimeException('boom'));
        });

        try {
            $this->app->make(ReportSummaryWorkbookBuilder::class)->build(new ReportFilters(2026));
            $this->fail('A RuntimeException was expected.');
        } catch (RuntimeException) {
            $this->assertSame($before, glob(sys_get_temp_dir().'/tpvs-report-*') ?: []);
        }
    }

    /** The example of SPEC 33: EAGLERS, two weeks at 8.00%. */
    private function eaglers(): void
    {
        $company = Company::factory()->create(['name' => 'EAGLERS']);

        $this->record($company, [
            'commission_percentage' => '8.00',
            'week' => 44,
            'week_start_date' => '2026-10-26',
            'week_end_date' => '2026-11-01',
        ], ['25829.97']);
        $this->record($company, [
            'commission_percentage' => '8.00',
            'week' => 45,
            'week_start_date' => '2026-11-02',
            'week_end_date' => '2026-11-08',
        ], ['37121.16']);
    }

    private function workbook(ReportFilters $filters): Spreadsheet
    {
        $path = $this->app->make(ReportSummaryWorkbookBuilder::class)->build($filters);
        $this->cleanup[] = $path;

        return IOFactory::load($path);
    }

    private function sheet(ReportFilters $filters): Worksheet
    {
        return $this->workbook($filters)->getSheetByName('Reporte');
    }

    /**
     * @return list<mixed>
     */
    private function row(Worksheet $sheet, int $row): array
    {
        return array_map(
            static fn (string $column): mixed => $sheet->getCell($column.$row)->getValue(),
            ['A', 'B', 'C', 'D', 'E'],
        );
    }

    /**
     * Read the blocks back from the sheet: a block starts at a filled company
     * name, its record rows are the rows with a week label, and it ends at TOTAL.
     *
     * @return array<string, array{rows: list<int>, total: int}>
     */
    private function blocks(Worksheet $sheet): array
    {
        $blocks = [];
        $current = null;

        foreach (range(1, $sheet->getHighestRow()) as $row) {
            $label = $sheet->getCell('A'.$row)->getValue();

            if ($sheet->getStyle('A'.$row)->getFill()->getFillType() === Fill::FILL_SOLID) {
                $current = (string) $label;
                $blocks[$current] = ['rows' => [], 'total' => 0];
            } elseif ($current !== null && $label === 'TOTAL') {
                $blocks[$current]['total'] = $row;
                $current = null;
            } elseif ($current !== null && $label !== null) {
                $blocks[$current]['rows'][] = $row;
            }
        }

        return $blocks;
    }

    /** Amounts compared in integer cents, so float noise cannot hide or invent a difference. */
    private function cents(mixed $value): int
    {
        return (int) round(((float) $value) * 100);
    }

    private function format(Worksheet $sheet, string $coordinate): string
    {
        return $sheet->getStyle($coordinate)->getNumberFormat()->getFormatCode();
    }

    private function border(Worksheet $sheet, string $coordinate, string $side): string
    {
        $borders = $sheet->getStyle($coordinate)->getBorders();

        $border = match ($side) {
            'top' => $borders->getTop(),
            'right' => $borders->getRight(),
            'bottom' => $borders->getBottom(),
            'left' => $borders->getLeft(),
        };

        return $border->getBorderStyle();
    }
}
