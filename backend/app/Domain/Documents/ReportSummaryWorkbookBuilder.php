<?php

namespace App\Domain\Documents;

use App\Domain\Reports\ReportFilters;
use App\Domain\Reports\ReportQuery;
use App\Domain\Shared\Money;
use App\Models\Record;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Throwable;

/**
 * The `resumen` report (SPEC 33): one sheet with a block per company, one row
 * per CONFIRMED record and the totals of GET /api/reports. Every cell holds a
 * value stored by Laravel; nothing is a formula. Reference layout:
 * docs/design/templates/ReportWorkbook.xlsx.
 */
class ReportSummaryWorkbookBuilder
{
    public const SHEET_TITLE = 'Reporte';

    public const ACCOUNTING = '_-"$"* #,##0.00_-;\-"$"* #,##0.00_-;_-"$"* "-"??_-;_-@_-';

    public const PERCENTAGE = '0.00%';

    public const COMPANY_FILL = '9DC3E6';

    private const FONT = 'Calibri';

    private const FONT_SIZE = 11;

    private const LABEL_WIDTH = 21.44;

    private const AMOUNT_WIDTH = 12.66;

    /** Characters of an uppercase week label that fit on one line of column A. */
    private const LABEL_CHARS_PER_LINE = 21;

    private const LINE_HEIGHT = 14.4;

    private const HEADERS = ['INGRESO', '% COMISIÓN', 'COMISIÓN', 'RETORNO'];

    public function __construct(
        private readonly ReportQuery $reports,
        private readonly SpanishDateFormatter $dates,
    ) {}

    /**
     * Build the workbook and return the path of a temporary `.xlsx`.
     * The caller owns the file and must delete it.
     */
    public function build(ReportFilters $filters): string
    {
        $path = TemporaryFile::create('tpvs-report-');
        $spreadsheet = null;

        try {
            $spreadsheet = $this->compose($filters);
            (new Xlsx($spreadsheet))->save($path);

            return $path;
        } catch (Throwable $exception) {
            @unlink($path);

            throw $exception;
        } finally {
            $spreadsheet?->disconnectWorksheets();
        }
    }

    private function compose(ReportFilters $filters): Spreadsheet
    {
        $records = $this->reports->export($filters)->groupBy('company_id');

        $spreadsheet = new Spreadsheet;
        $spreadsheet->getDefaultStyle()->getFont()->setName(self::FONT)->setSize(self::FONT_SIZE);

        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle(self::SHEET_TITLE);
        $sheet->getColumnDimension('A')->setWidth(self::LABEL_WIDTH);
        $sheet->getStyle('A:A')->getAlignment()->setWrapText(true);
        foreach (['B', 'C', 'D', 'E'] as $column) {
            $sheet->getColumnDimension($column)->setWidth(self::AMOUNT_WIDTH);
        }

        $row = 1;
        foreach ($this->reports->companies($filters) as $company) {
            $row = $this->companyBlock($sheet, $row, $company, $records->get($company['company']['id'], collect()));
            $row += 2; // one empty row between blocks, or before TOTAL GLOBAL
        }

        $this->globalTotal($sheet, $row, $this->reports->totals($filters));

        return $spreadsheet;
    }

    /**
     * Write one company block starting at $first and return the row of its TOTAL.
     *
     * @param  array{company: array{id: int, name: string}, income_total: string, commission_total: string, return_total: string}  $company
     * @param  Collection<int, Record>  $records
     */
    private function companyBlock(Worksheet $sheet, int $first, array $company, Collection $records): int
    {
        $this->text($sheet, 'A'.$first, $company['company']['name']);
        $name = $sheet->getStyle('A'.$first);
        $name->getFont()->setBold(true);
        $name->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::COMPANY_FILL);
        $name->getBorders()->getOutline()->setBorderStyle(Border::BORDER_MEDIUM);

        $headerRow = $first + 1;
        foreach (self::HEADERS as $index => $header) {
            $this->text($sheet, chr(ord('B') + $index).$headerRow, $header);
        }
        $sheet->getStyle("B{$headerRow}:E{$headerRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $row = $headerRow + 2; // the row after the header stays empty
        foreach ($records as $record) {
            $label = $this->dates->shortWeekRange($record->week_start_date, $record->week_end_date);

            $this->text($sheet, 'A'.$row, $label);
            $sheet->getStyle('A'.$row)->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
            $sheet->getRowDimension($row)->setRowHeight($this->labelLines($label) * self::LINE_HEIGHT);

            $this->money($sheet, 'B'.$row, $record->income_total ?? '0.00');
            $this->percentage($sheet, 'C'.$row, (string) $record->commission_percentage);
            $this->money($sheet, 'D'.$row, $record->commission_total ?? '0.00');
            $this->money($sheet, 'E'.$row, $record->return_total ?? '0.00');
            $row++;
        }

        $totalRow = $row + 1; // one empty row before TOTAL
        $this->text($sheet, 'A'.$totalRow, 'TOTAL');
        $this->money($sheet, 'B'.$totalRow, $company['income_total']);
        $this->money($sheet, 'D'.$totalRow, $company['commission_total']);
        $this->money($sheet, 'E'.$totalRow, $company['return_total']);
        $sheet->getStyle("B{$totalRow}:E{$totalRow}")->getFont()->setBold(true);

        $sheet->getStyle("A{$first}:E{$totalRow}")->getBorders()->getOutline()->setBorderStyle(Border::BORDER_MEDIUM);

        return $totalRow;
    }

    /**
     * @param  array{income_total: string, commission_total: string, return_total: string}  $totals
     */
    private function globalTotal(Worksheet $sheet, int $row, array $totals): void
    {
        $this->text($sheet, 'A'.$row, 'TOTAL GLOBAL');
        $sheet->getStyle('A'.$row)->getFont()->setBold(true);
        $this->money($sheet, 'B'.$row, $totals['income_total']);
        $this->money($sheet, 'D'.$row, $totals['commission_total']);
        $this->money($sheet, 'E'.$row, $totals['return_total']);
    }

    /**
     * Excel does not grow wrapped rows when it opens a file, so the height is
     * set from the lines the label takes when wrapped on word boundaries.
     */
    private function labelLines(string $label): int
    {
        $lines = 1;
        $length = 0;

        foreach (explode(' ', $label) as $word) {
            $needed = $length === 0 ? mb_strlen($word) : $length + 1 + mb_strlen($word);

            if ($length > 0 && $needed > self::LABEL_CHARS_PER_LINE) {
                $lines++;
                $length = mb_strlen($word);
            } else {
                $length = $needed;
            }
        }

        return $lines;
    }

    private function text(Worksheet $sheet, string $coordinate, string $value): void
    {
        $sheet->getCell($coordinate)->setValueExplicit($value, DataType::TYPE_STRING);
    }

    /** Laravel's decimal string becomes a number only here, when the cell is written. */
    private function money(Worksheet $sheet, string $coordinate, string|int $value): void
    {
        $sheet->getCell($coordinate)->setValueExplicit((float) Money::fromDecimal($value)->toDecimal(), DataType::TYPE_NUMERIC);
        $sheet->getStyle($coordinate)->getNumberFormat()->setFormatCode(self::ACCOUNTING);
    }

    /** `8.00` is stored as `0.08` and shown as `8.00%`. */
    private function percentage(Worksheet $sheet, string $coordinate, string $value): void
    {
        $sheet->getCell($coordinate)->setValueExplicit((float) $value / 100, DataType::TYPE_NUMERIC);
        $sheet->getStyle($coordinate)->getNumberFormat()->setFormatCode(self::PERCENTAGE);
    }
}
