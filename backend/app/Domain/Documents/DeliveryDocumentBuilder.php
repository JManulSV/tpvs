<?php

namespace App\Domain\Documents;

use App\Domain\Deliveries\CashBreakdown;
use App\Domain\Deliveries\DeliveryInputNormalizer;
use App\Domain\Deliveries\DeliverySplit;
use App\Domain\Shared\Money;
use App\Models\Delivery;
use PhpOffice\PhpWord\Element\Section;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Settings;
use PhpOffice\PhpWord\SimpleType\Jc;
use PhpOffice\PhpWord\SimpleType\TblWidth;
use PhpOffice\PhpWord\Style\Table as TableStyle;
use RuntimeException;
use Throwable;

class DeliveryDocumentBuilder
{
    private const FONT = 'Calibri';

    private const FONT_SIZE = 11;

    /** Letter width (12240) minus the 1134-twip left and right margins. */
    private const CONTENT_WIDTH = 9972;

    private const CITY = 'Guadalajara, Jalisco';

    private const COLOR_SECONDARY = '808080';

    private const COLOR_PANEL = 'F2F2F2';

    private const COLOR_BORDER = 'BFBFBF';

    private const COLOR_HEADER = 'E6E6E6';

    private const COLOR_SECTION_BAR = '595959';

    private const TABLE_FONT_SIZE = 9.5;

    /** Maximum image box in points, sized so the receipt fits on one Letter page. */
    private const IMAGE_MAX_WIDTH = 300;

    private const IMAGE_MAX_HEIGHT = 160;

    public function __construct(
        private readonly DeliveryInputNormalizer $normalizer,
        private readonly CashBreakdown $cash,
        private readonly MoneyToWordsService $moneyToWords,
        private readonly SpanishDateFormatter $dates,
    ) {}

    /**
     * Build the delivery receipt and return the path of a temporary `.docx`.
     * The caller owns the file and must delete it.
     */
    public function build(
        Delivery $delivery,
        string $imagePath,
        string $documentReturnAmount,
        bool $customerWillGiveChange,
    ): string {
        $delivery->loadMissing('record', 'cashDenominations');

        $temporaryImage = null;
        $documentPath = null;

        try {
            [$imagePath, $temporaryImage] = $this->imageForDocument($imagePath);

            $documentPath = TemporaryFile::create('tpvs-delivery-');
            $phpWord = $this->compose($delivery, $imagePath, $documentReturnAmount, $customerWillGiveChange);

            IOFactory::createWriter($phpWord, 'Word2007')->save($documentPath);

            return $documentPath;
        } catch (Throwable $exception) {
            if ($documentPath !== null) {
                @unlink($documentPath);
            }

            throw $exception;
        } finally {
            if ($temporaryImage !== null) {
                @unlink($temporaryImage);
            }
        }
    }

    private function compose(
        Delivery $delivery,
        string $imagePath,
        string $documentReturnAmount,
        bool $customerWillGiveChange,
    ): PhpWord {
        Settings::setOutputEscapingEnabled(true);

        $record = $delivery->record;
        $denominations = $delivery->cashDenominations
            ->mapWithKeys(fn ($row): array => [
                (string) $this->normalizer->canonicalDenomination((string) $row->value) => (int) $row->quantity,
            ]);
        $cashTotal = $this->cash->cashTotal(
            $denominations->map(fn (int $quantity, string $value): array => compact('value', 'quantity'))->values()->all(),
        );
        $reconciliation = $this->cash->documentCashReconciliation(
            $documentReturnAmount,
            $denominations->map(fn (int $quantity, string $value): array => compact('value', 'quantity'))->values()->all(),
            $customerWillGiveChange,
        );

        $split = DeliverySplit::calculate(
            (string) $delivery->prepared_return_amount,
            (string) $delivery->requested_cash_amount,
            (string) $delivery->cash_commission_percentage,
        );
        // What the customer receives in total: the transfer plus the adjusted cash (SPEC 28).
        $receivedAmount = Money::fromDecimal($split->transferAmount)
            ->add(Money::fromDecimal($documentReturnAmount))
            ->toDecimal();

        $phpWord = new PhpWord;
        $phpWord->setDefaultFontName(self::FONT);
        $phpWord->setDefaultAsianFontName(self::FONT);
        $phpWord->setDefaultFontSize(self::FONT_SIZE);
        $phpWord->setDefaultParagraphStyle(['spaceAfter' => 0, 'spacing' => 0]);

        $section = $phpWord->addSection([
            'pageSizeW' => 12240,
            'pageSizeH' => 15840,
            'marginTop' => 1134,
            'marginBottom' => 2835,
            'footerHeight' => 1134,
            'marginLeft' => 1134,
            'marginRight' => 1134,
        ]);

        $this->addHeader($section, $delivery);

        $this->addStatement(
            $section,
            mb_strtoupper($delivery->delivered_by_name),
            $receivedAmount,
            $this->dates->weekRange($record->week_start_date, $record->week_end_date),
        );

        $this->addImagePanel($section, $imagePath);

        $this->addSectionTitle($section, 'FORMA DE ENTREGA', 'Mismos que se entregan de la siguiente manera:');
        $this->addReturnSplitTable($section, $delivery, $split);

        // Without cash to deliver there is no breakdown, gross cash, document amount or change to print.
        if ($split->hasCash()) {
            $section->addTextBreak();
            $this->addCashTable($section, $denominations->all());

            $section->addText(
                'Total: '.$this->money($cashTotal),
                ['bold' => true],
                ['alignment' => Jc::END, 'spaceBefore' => 60],
            );
            $section->addText(
                'Importe de entrega: '.$this->money($documentReturnAmount),
                ['bold' => true],
                ['alignment' => Jc::END],
            );

            if ($reconciliation['change_amount'] !== null) {
                $section->addText(
                    'Cambio que dará el cliente: '.$this->money($reconciliation['change_amount']),
                    ['bold' => true],
                    ['alignment' => Jc::END],
                );
            }
        }

        $this->addSignatures($section, $delivery);

        return $phpWord;
    }

    /**
     * Title and subtitle on the left, date and city on the right, over a
     * 2¼ pt black rule that spans the page.
     */
    private function addHeader(Section $section, Delivery $delivery): void
    {
        $table = $section->addTable($this->layoutTableStyle());
        $rule = ['borderBottomSize' => 18, 'borderBottomColor' => '000000'];
        $leftWidth = 5486;

        $table->addRow();
        $left = $table->addCell($leftWidth, $rule);
        $left->addText('RECIBO DE ENTREGA', ['bold' => true, 'size' => 20]);
        $left->addText('Uso de terminal bancaria', ['color' => self::COLOR_SECONDARY]);

        $right = $table->addCell(self::CONTENT_WIDTH - $leftWidth, array_merge($rule, ['valign' => 'bottom']));
        $right->addText($this->dates->longDate($delivery->delivery_date), ['bold' => true], ['alignment' => Jc::END]);
        $right->addText(self::CITY, ['color' => self::COLOR_SECONDARY], ['alignment' => Jc::END]);
    }

    /**
     * The opening sentence. The name, the amount with its words and the week
     * are bold; the sentence ends with a period.
     */
    private function addStatement(Section $section, string $deliveredBy, string $amount, string $weekRange): void
    {
        $bold = ['bold' => true];
        $run = $section->addTextRun(['alignment' => Jc::BOTH, 'spaceBefore' => 240, 'spaceAfter' => 240]);

        $run->addText('Mediante la presente hago constar que recibí por parte del ');
        $run->addText('C. '.$deliveredBy, $bold);
        $run->addText(', la cantidad de ');
        $run->addText($this->money($amount).' ('.$this->moneyToWords->convert($amount).')', $bold);
        $run->addText(' por concepto del uso de la terminal bancaria, correspondiente a la semana del ');
        $run->addText($weekRange, $bold);
        $run->addText('.');
    }

    /**
     * The image centered in a full-width grey panel with a thin border. The
     * image keeps its SPEC 29 box and is never enlarged.
     */
    private function addImagePanel(Section $section, string $imagePath): void
    {
        $table = $section->addTable([
            'width' => self::CONTENT_WIDTH,
            'unit' => TblWidth::TWIP,
            'layout' => TableStyle::LAYOUT_FIXED,
            'borderSize' => 4,
            'borderColor' => self::COLOR_BORDER,
            'cellMargin' => 120,
        ]);

        $table->addRow();
        [$width, $height] = $this->scaledImageSize($imagePath);
        $table->addCell(self::CONTENT_WIDTH, ['bgColor' => self::COLOR_PANEL])->addImage($imagePath, [
            'width' => $width,
            'height' => $height,
            'alignment' => Jc::CENTER,
        ]);
    }

    /**
     * A borderless, full-width table used only to place content side by side.
     *
     * @return array<string, mixed>
     */
    private function layoutTableStyle(): array
    {
        return [
            'width' => self::CONTENT_WIDTH,
            'unit' => TblWidth::TWIP,
            'layout' => TableStyle::LAYOUT_FIXED,
            'cellMarginLeft' => 0,
            'cellMarginRight' => 0,
            'cellMarginBottom' => 100,
        ];
    }

    /**
     * Bold uppercase title with a dark bar on its left and, optionally, a
     * short grey note aligned to the right.
     */
    private function addSectionTitle(Section $section, string $title, ?string $aside = null): void
    {
        $table = $section->addTable($this->layoutTableStyle());
        $titleWidth = $aside === null ? self::CONTENT_WIDTH : 4372;
        $spacing = ['spaceBefore' => 280, 'spaceAfter' => 40];

        $table->addRow();
        $table->addCell($titleWidth, [
            'borderLeftSize' => 24,
            'borderLeftColor' => self::COLOR_SECTION_BAR,
            'valign' => 'bottom',
        ])->addText($title, ['bold' => true, 'size' => 10], $spacing + ['indentation' => ['left' => 120]]);

        if ($aside !== null) {
            $table->addCell(self::CONTENT_WIDTH - $titleWidth, ['valign' => 'bottom'])->addText(
                $aside,
                ['size' => self::TABLE_FONT_SIZE, 'color' => self::COLOR_SECONDARY],
                $spacing + ['alignment' => Jc::END],
            );
        }
    }

    /**
     * TIPO | COMISIÓN | RETORNO, always with both rows. Only the extra cash
     * commission is shown: the base commission is already out of the official return.
     * The cash row shows the stored net cash; the adjusted amount is printed below.
     */
    private function addReturnSplitTable(Section $section, Delivery $delivery, DeliverySplit $split): void
    {
        $widths = [4372, 2800, 2800];
        $alignments = [Jc::START, Jc::END, Jc::END];

        $table = $section->addTable($this->dataTableStyle());

        $table->addRow();
        foreach (['TIPO', 'COMISIÓN', 'RETORNO'] as $i => $label) {
            $table->addCell($widths[$i], $this->dataCellStyle(self::COLOR_HEADER))
                ->addText($label, ['bold' => true, 'size' => self::TABLE_FONT_SIZE], ['alignment' => $alignments[$i]]);
        }

        $rows = [
            ['Transferencia', $this->money('0.00'), $this->money($split->transferAmount)],
            [
                'Efectivo',
                $split->cashCommissionPercentage.'% · '.$this->money((string) $delivery->cash_commission),
                $this->money((string) $delivery->cash_amount),
            ],
        ];

        foreach ($rows as $row) {
            $table->addRow();
            foreach ($row as $i => $value) {
                $table->addCell($widths[$i], $this->dataCellStyle())->addText(
                    $value,
                    ['size' => self::TABLE_FONT_SIZE] + ($i === 2 ? ['bold' => true] : []),
                    ['alignment' => $alignments[$i]],
                );
            }
        }
    }

    /**
     * Full-width data table without vertical borders; rows are separated by
     * the bottom border of their cells.
     *
     * @return array<string, mixed>
     */
    private function dataTableStyle(int $width = self::CONTENT_WIDTH): array
    {
        return [
            'width' => $width,
            'unit' => TblWidth::TWIP,
            'layout' => TableStyle::LAYOUT_FIXED,
            'cellMarginTop' => 50,
            'cellMarginBottom' => 50,
            'cellMarginLeft' => 100,
            'cellMarginRight' => 100,
        ];
    }

    /** @return array<string, mixed> */
    private function dataCellStyle(?string $fill = null): array
    {
        return array_filter([
            'borderBottomSize' => 4,
            'borderBottomColor' => self::COLOR_BORDER,
            'bgColor' => $fill,
            'valign' => 'center',
        ], fn ($value): bool => $value !== null);
    }

    /** @param  array<string, int>  $quantities  keyed by canonical denomination */
    private function addCashTable(Section $section, array $quantities): void
    {
        $table = $section->addTable([
            'borderSize' => 6,
            'borderColor' => '000000',
            'alignment' => Jc::CENTER,
            'cellMargin' => 40,
        ]);

        $header = ['bold' => true];
        $table->addRow();
        $table->addCell(2800)->addText('DENOMINACION', $header, ['alignment' => Jc::CENTER]);
        $table->addCell(2000)->addText('CANTIDAD', $header, ['alignment' => Jc::CENTER]);
        $table->addCell(2800)->addText('TOTAL', $header, ['alignment' => Jc::CENTER]);

        foreach (CashBreakdown::DENOMINATIONS as $value) {
            $quantity = $quantities[$value] ?? 0;

            $table->addRow();
            $table->addCell(2800)->addText($this->denominationLabel($value), [], ['alignment' => Jc::END]);
            $table->addCell(2000)->addText((string) $quantity, [], ['alignment' => Jc::CENTER]);
            $table->addCell(2800)->addText(
                $this->money($this->cash->cashTotal([['value' => $value, 'quantity' => $quantity]])),
                [],
                ['alignment' => Jc::END],
            );
        }
    }

    private function addSignatures(Section $section, Delivery $delivery): void
    {
        $footer = $section->addFooter();

        $table = $footer->addTable(['alignment' => Jc::CENTER]);

        $table->addRow();
        $table->addCell(4500)->addText('ENTREGA', ['bold' => true], ['alignment' => Jc::CENTER]);
        $table->addCell(4500)->addText('RECIBE', ['bold' => true], ['alignment' => Jc::CENTER]);

        $table->addRow(900);
        $table->addCell(4500, ['valign' => 'bottom'])->addText('____________________', [], ['alignment' => Jc::CENTER]);
        $table->addCell(4500, ['valign' => 'bottom'])->addText('____________________', [], ['alignment' => Jc::CENTER]);

        $table->addRow();
        $table->addCell(4500)->addText(
            mb_strtoupper($delivery->delivered_by_name),
            ['size' => 10],
            ['alignment' => Jc::CENTER],
        );
        $table->addCell(4500)->addText(
            mb_strtoupper((string) $delivery->received_by_name),
            ['size' => 10],
            ['alignment' => Jc::CENTER],
        );
    }

    /**
     * JPEG and PNG are used as stored. WebP is converted to a temporary PNG
     * because Word does not reliably render it; the original is never touched.
     *
     * @return array{0: string, 1: string|null} the path to embed and the temporary file to delete
     */
    private function imageForDocument(string $imagePath): array
    {
        $metadata = @getimagesize($imagePath);

        if ($metadata === false) {
            throw new RuntimeException('The image could not be read for the document.');
        }

        return match ($metadata['mime']) {
            'image/jpeg', 'image/png' => [$imagePath, null],
            'image/webp' => $this->convertWebpToPng($imagePath),
            default => throw new RuntimeException('Unsupported image type for the document.'),
        };
    }

    /** @return array{0: string, 1: string} */
    private function convertWebpToPng(string $imagePath): array
    {
        $source = @imagecreatefromwebp($imagePath);

        if ($source === false) {
            throw new RuntimeException('The WebP image could not be converted for the document.');
        }

        $target = TemporaryFile::create('tpvs-image-');

        try {
            imagepalettetotruecolor($source);
            imagealphablending($source, true);
            imagesavealpha($source, true);

            if (! imagepng($source, $target)) {
                throw new RuntimeException('The WebP image could not be converted for the document.');
            }
        } catch (Throwable $exception) {
            @unlink($target);

            throw $exception;
        } finally {
            imagedestroy($source);
        }

        return [$target, $target];
    }

    /** @return array{0: int, 1: int} */
    private function scaledImageSize(string $imagePath): array
    {
        [$width, $height] = getimagesize($imagePath);

        $scale = min(self::IMAGE_MAX_WIDTH / $width, self::IMAGE_MAX_HEIGHT / $height, 1);

        return [max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale))];
    }

    /** "1000.00" => "1000", "0.50" => "0.5" */
    private function denominationLabel(string $value): string
    {
        return rtrim(rtrim($value, '0'), '.');
    }

    /** "9800.50" => "$9,800.50" */
    private function money(string $amount): string
    {
        [$whole, $fraction] = explode('.', Money::fromDecimal($amount)->toDecimal());

        return '$'.number_format((int) $whole).'.'.$fraction;
    }
}
