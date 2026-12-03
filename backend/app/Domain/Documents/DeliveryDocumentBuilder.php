<?php

namespace App\Domain\Documents;

use App\Domain\Deliveries\CashBreakdown;
use App\Domain\Deliveries\DeliveryInputNormalizer;
use App\Domain\Deliveries\DeliverySplit;
use App\Domain\Shared\Money;
use App\Models\Delivery;
use PhpOffice\PhpWord\Element\Cell;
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

    /** Space, in twips, between the right edge of the cards and the right page margin. */
    private const CARD_RIGHT_INSET = 180;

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
        // The RETURN total: the transfer plus the net cash, with its cents (SPEC 34). The
        // statement and the TOTAL row print this same value; the document amount only drives
        // the cash breakdown and its cards.
        $returnTotal = $this->sum($split->transferAmount, (string) $delivery->cash_amount);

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
            $returnTotal,
            $this->dates->weekRange($record->week_start_date, $record->week_end_date),
        );

        $this->addImagePanel($section, $imagePath);

        $this->addSectionTitle($section, 'FORMA DE ENTREGA', 'Mismos que se entregan de la siguiente manera:');
        $this->addReturnSplitTable($section, $delivery, $split, $returnTotal);

        // Always printed, so every receipt has the same structure (SPEC 32). Without cash
        // the breakdown is empty by rule: every row, both cards are $0.00 and no change is possible.
        $this->addSectionTitle($section, 'DESGLOSE DE EFECTIVO');
        $this->addCashSection(
            $section,
            $denominations->all(),
            $cashTotal,
            $documentReturnAmount,
            $reconciliation['change_amount'],
        );

        // Word adds a full-size empty paragraph after a table that ends the body, and on a
        // nearly full page that paragraph alone opens a blank second page. End with a 1 pt one.
        $this->addSpacer($section, 0);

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
        $run = $section->addTextRun(['alignment' => Jc::BOTH, 'spaceBefore' => 160, 'spaceAfter' => 160]);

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
            'cellMargin' => 60,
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
    private function layoutTableStyle(int $bottomMargin = 100): array
    {
        return [
            'width' => self::CONTENT_WIDTH,
            'unit' => TblWidth::TWIP,
            'layout' => TableStyle::LAYOUT_FIXED,
            'cellMarginLeft' => 0,
            'cellMarginRight' => 0,
            'cellMarginBottom' => $bottomMargin,
        ];
    }

    /**
     * Bold uppercase title with a dark bar on its left and, optionally, a
     * short grey note aligned to the right.
     */
    private function addSectionTitle(Section $section, string $title, ?string $aside = null): void
    {
        $titleWidth = $aside === null ? self::CONTENT_WIDTH : 4372;
        $spacing = ['spaceBefore' => 0, 'spaceAfter' => 0];

        // Word and LibreOffice merge tables that touch; a paragraph keeps each one separate.
        $this->addSpacer($section, 160);
        $table = $section->addTable($this->layoutTableStyle(40));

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

        $this->addSpacer($section, 0);
    }

    /** An almost invisible paragraph: vertical room, and a break between two tables. */
    private function addSpacer(Section $section, int $twips): void
    {
        $section->addText('', ['size' => 1], ['spaceBefore' => $twips, 'spaceAfter' => 0]);
    }

    /**
     * TIPO | SOLICITADO | COMISIÓN | RETORNO, always with both rows. Only the extra cash
     * commission is shown: the base commission is already out of the official return.
     * The cash row shows the stored net cash; the adjusted amount is printed below.
     */
    private function addReturnSplitTable(Section $section, Delivery $delivery, DeliverySplit $split, string $returnTotal): void
    {
        $widths = [2772, 2400, 2400, 2400];
        $alignments = [Jc::START, Jc::END, Jc::END, Jc::END];
        $returnColumn = 3;

        $table = $section->addTable($this->dataTableStyle());

        $table->addRow();
        foreach (['TIPO', 'SOLICITADO', 'COMISIÓN', 'RETORNO'] as $i => $label) {
            $table->addCell($widths[$i], $this->dataCellStyle(self::COLOR_HEADER))
                ->addText($label, ['bold' => true, 'size' => self::TABLE_FONT_SIZE], ['alignment' => $alignments[$i]]);
        }

        $rows = [
            // SOLICITADO is the base before the extra commission: SOLICITADO − COMISIÓN = RETORNO.
            ['Transferencia', $this->money($split->transferAmount), $this->money('0.00'), $this->money($split->transferAmount)],
            [
                'Efectivo',
                $this->money($split->requestedCashAmount),
                $split->cashCommissionPercentage.'% · '.$this->money((string) $delivery->cash_commission),
                $this->money((string) $delivery->cash_amount),
            ],
        ];

        foreach ($rows as $row) {
            $table->addRow();
            foreach ($row as $i => $value) {
                $table->addCell($widths[$i], $this->dataCellStyle())->addText(
                    $value,
                    ['size' => self::TABLE_FONT_SIZE] + ($i === $returnColumn ? ['bold' => true] : []),
                    ['alignment' => $alignments[$i]],
                );
            }
        }

        // Each column adds up both rows, so the RETURN total uses the cash before the
        // document amount rounds it (5,214.91, not 5,214.00). The statement prints it too.
        $total = [
            'TOTAL',
            $this->money($this->sum($split->transferAmount, $split->requestedCashAmount)),
            $this->money((string) $delivery->cash_commission),
            $this->money($returnTotal),
        ];

        $table->addRow();
        foreach ($total as $i => $value) {
            $table->addCell($widths[$i], $this->dataCellStyle(self::COLOR_HEADER))
                ->addText($value, ['bold' => true, 'size' => self::TABLE_FONT_SIZE], ['alignment' => $alignments[$i]]);
        }
    }

    private function sum(string $a, string $b): string
    {
        return Money::fromDecimal($a)->add(Money::fromDecimal($b))->toDecimal();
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
            'cellMarginTop' => 25,
            'cellMarginBottom' => 25,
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

    /**
     * The denomination table on the left and the total cards on the right.
     *
     * @param  array<string, int>  $quantities  keyed by canonical denomination
     */
    private function addCashSection(
        Section $section,
        array $quantities,
        string $cashTotal,
        string $documentReturnAmount,
        ?string $changeAmount,
    ): void {
        $tableWidth = 5784;
        $gap = 288;
        $cardsWidth = self::CONTENT_WIDTH - $tableWidth - $gap;

        $layout = $section->addTable($this->layoutTableStyle(0));
        $layout->addRow();

        $this->addCashTable($layout->addCell($tableWidth), $tableWidth, $quantities);
        $layout->addCell($gap);

        $cards = $layout->addCell($cardsWidth);
        // Cards are nested tables. One as wide as its column puts its right border on the page
        // margin, and Word (which positions nested tables differently from LibreOffice) draws
        // the thick border of IMPORTE DE ENTREGA past it. Leave room on the right.
        $cardWidth = $cardsWidth - self::CARD_RIGHT_INSET;
        $this->addCard($cards, $cardWidth, 'Total en efectivo', ['size' => self::TABLE_FONT_SIZE], $cashTotal, 16, [
            'borderSize' => 4,
            'borderColor' => self::COLOR_BORDER,
        ]);
        $this->addCardGap($cards);
        $this->addCard($cards, $cardWidth, 'IMPORTE DE ENTREGA', ['size' => 10, 'bold' => true], $documentReturnAmount, 24, [
            'borderSize' => 12,
            'borderColor' => '000000',
        ]);

        if ($changeAmount !== null) {
            $this->addCardGap($cards);
            $this->addCard($cards, $cardWidth, 'Cambio que dará el cliente', ['size' => self::TABLE_FONT_SIZE], $changeAmount, 16, [], self::COLOR_HEADER);
        }
    }

    /**
     * DENOMINACIÓN | CANTIDAD | TOTAL for the 11 official denominations. Rows
     * with a quantity are bold on a grey fill; rows in zero are grey text.
     *
     * @param  array<string, int>  $quantities  keyed by canonical denomination
     */
    private function addCashTable(Cell $container, int $width, array $quantities): void
    {
        $widths = [2184, 1600, $width - 2184 - 1600];
        $alignments = [Jc::START, Jc::CENTER, Jc::END];

        $table = $container->addTable($this->dataTableStyle($width));

        $table->addRow();
        foreach (['DENOMINACIÓN', 'CANTIDAD', 'TOTAL'] as $i => $label) {
            $table->addCell($widths[$i], $this->dataCellStyle(self::COLOR_HEADER))
                ->addText($label, ['bold' => true, 'size' => self::TABLE_FONT_SIZE], ['alignment' => $alignments[$i]]);
        }

        foreach (CashBreakdown::DENOMINATIONS as $value) {
            $quantity = $quantities[$value] ?? 0;
            $font = $quantity > 0
                ? ['size' => self::TABLE_FONT_SIZE, 'bold' => true]
                : ['size' => self::TABLE_FONT_SIZE, 'color' => self::COLOR_SECONDARY];
            $values = [
                $this->denominationLabel($value),
                (string) $quantity,
                $this->money($this->cash->cashTotal([['value' => $value, 'quantity' => $quantity]])),
            ];

            $table->addRow();
            foreach ($values as $i => $text) {
                $table->addCell($widths[$i], $this->dataCellStyle($quantity > 0 ? self::COLOR_HEADER : null))
                    ->addText($text, $font, ['alignment' => $alignments[$i]]);
            }
        }
    }

    /**
     * A one-cell table: the label on top and the amount, bold and right-aligned, below.
     *
     * @param  array<string, mixed>  $labelFont
     * @param  array<string, mixed>  $border
     */
    private function addCard(
        Cell $container,
        int $width,
        string $label,
        array $labelFont,
        string $amount,
        int $amountSize,
        array $border,
        ?string $fill = null,
    ): void {
        $table = $container->addTable($border + [
            'width' => $width,
            'unit' => TblWidth::TWIP,
            'layout' => TableStyle::LAYOUT_FIXED,
            'cellMargin' => 90,
        ]);

        $table->addRow();
        $cell = $table->addCell($width, $fill === null ? [] : ['bgColor' => $fill]);
        $cell->addText($label, $labelFont);
        $cell->addText($this->money($amount), ['bold' => true, 'size' => $amountSize], ['alignment' => Jc::END]);
    }

    private function addCardGap(Cell $container): void
    {
        $container->addText('', ['size' => 4], ['spaceAfter' => 80]);
    }

    /**
     * ENTREGA and RECIBE in the footer of every receipt: blank space to sign,
     * a solid line, the label and the name. Without a receiver name the
     * RECIBE side reads «Nombre y firma» in grey.
     */
    private function addSignatures(Section $section, Delivery $delivery): void
    {
        $footer = $section->addFooter();
        $signatureWidth = 4300;
        $gap = 1000;
        $line = ['borderTopSize' => 6, 'borderTopColor' => '000000'];
        $label = ['bold' => true, 'size' => self::TABLE_FONT_SIZE];
        $center = ['alignment' => Jc::CENTER];

        // Room to sign by hand above the line. Most of it comes from the margins: the body
        // ends 2835 twips above the page edge and the footer starts 1134 above it. The whole
        // footer must stay under that 1701-twip band, or Word and LibreOffice push the body up.
        $footer->addText('', ['size' => 1], ['spaceAfter' => 300]);

        $table = $footer->addTable([
            'alignment' => Jc::CENTER,
            'width' => 2 * $signatureWidth + $gap,
            'unit' => TblWidth::TWIP,
            'layout' => TableStyle::LAYOUT_FIXED,
            'cellMarginTop' => 60,
        ]);

        $table->addRow();
        $table->addCell($signatureWidth, $line)->addText('ENTREGA', $label, $center);
        $table->addCell($gap);
        $table->addCell($signatureWidth, $line)->addText('RECIBE', $label, $center);

        $receivedBy = trim((string) $delivery->received_by_name);

        $table->addRow();
        $table->addCell($signatureWidth)->addText(mb_strtoupper($delivery->delivered_by_name), ['size' => 10], $center);
        $table->addCell($gap);
        $table->addCell($signatureWidth)->addText(
            $receivedBy === '' ? 'Nombre y firma' : mb_strtoupper($receivedBy),
            $receivedBy === '' ? ['size' => 10, 'color' => self::COLOR_SECONDARY] : ['size' => 10],
            $center,
        );

        // Same as the body: a footer that ends in a table gets a full-size paragraph in Word,
        // which makes the footer taller and pushes the body onto a second page.
        $footer->addText('', ['size' => 1], ['spaceBefore' => 0, 'spaceAfter' => 0]);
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

    /** "1000.00" => "$1,000", "0.50" => "$0.50" */
    private function denominationLabel(string $value): string
    {
        [$whole, $fraction] = explode('.', Money::fromDecimal($value)->toDecimal());

        return '$'.number_format((int) $whole).($fraction === '00' ? '' : '.'.$fraction);
    }

    /** "9800.50" => "$9,800.50" */
    private function money(string $amount): string
    {
        [$whole, $fraction] = explode('.', Money::fromDecimal($amount)->toDecimal());

        return '$'.number_format((int) $whole).'.'.$fraction;
    }
}
