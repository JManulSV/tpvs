<?php

namespace Tests\Feature;

use App\Domain\Documents\DeliveryDocumentBuilder;
use App\Domain\Documents\MoneyToWordsService;
use App\Models\Delivery;
use App\Models\DeliveryCashDenomination;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\Concerns\CreatesDeliveries;
use Tests\TestCase;
use ZipArchive;

class DeliveryDocumentBuilderTest extends TestCase
{
    use CreatesDeliveries, RefreshDatabase;

    /** @var list<string> */
    private array $cleanup = [];

    protected function tearDown(): void
    {
        foreach ($this->cleanup as $path) {
            @unlink($path);
        }

        parent::tearDown();
    }

    public function test_it_builds_the_office_receipt_with_all_expected_content(): void
    {
        $delivery = $this->delivery();

        $path = $this->build($delivery, $this->image('jpeg'));
        $text = $this->documentText($path);

        $this->assertStringContainsString('RECIBO DE ENTREGA', $text);
        $this->assertStringContainsString('Uso de terminal bancaria', $text);
        $this->assertStringContainsString('Miércoles 08 de julio de 2026', $text);
        $this->assertStringContainsString('Guadalajara, Jalisco', $text);
        $this->assertStringNotContainsString('GUADALAJARA, JALISCO.', $text);
        $this->assertStringContainsString('C. SOL QUEZAL FLORES GÓMEZ', $text);
        $this->assertStringContainsString('la cantidad de $920.00 (NOVECIENTOS VEINTE PESOS 00/100 M.N.)', $text);
        $this->assertStringContainsString('uso de la terminal bancaria', $text);
        $this->assertStringContainsString('07 DE SEPTIEMBRE AL 13 DE SEPTIEMBRE DE 2026', $text);
        $this->assertStringContainsString('Mismos que se entregan de la siguiente manera:', $text);
        $this->assertStringContainsString("Total en efectivo\n\$920.00", $text);
        $this->assertStringNotContainsString('Efectivo bruto', $text);
        $this->assertStringContainsString("IMPORTE DE ENTREGA\n\$920.00", $text);
        $this->assertStringNotContainsString('Cambio que dará el cliente', $text);
        $this->assertStringNotContainsString('Total: $', $text);
        $this->assertStringNotContainsString('Importe de entrega: $', $text);
        $this->assertStringNotContainsString('DENOMINACION', $text);
        // «RECIBO DE ENTREGA» is the title; the signature labels stand alone and live in the footer.
        $this->assertDoesNotMatchRegularExpression('/^(ENTREGA|RECIBE)$/m', $text);
    }

    public function test_the_statement_bolds_name_amount_and_week_and_ends_with_a_period(): void
    {
        $path = $this->build($this->delivery(), $this->image('jpeg'));

        $this->assertSame([
            'C. SOL QUEZAL FLORES GÓMEZ',
            '$920.00 (NOVECIENTOS VEINTE PESOS 00/100 M.N.)',
            '07 DE SEPTIEMBRE AL 13 DE SEPTIEMBRE DE 2026',
        ], $this->boldRunsOfParagraph($path, 'Mediante la presente'));
        $this->assertMatchesRegularExpression(
            '/^Mediante la presente hago constar que recibí por parte del C\. .+ DE 2026\.$/m',
            $this->documentText($path),
        );
    }

    public function test_body_and_footer_end_with_a_paragraph_so_word_adds_no_blank_page(): void
    {
        $cases = [
            [$this->delivery(), '920.00'],
            [$this->splitDelivery('0.00', '10.00', '0.00', '0.00', []), '0.00'],
        ];

        foreach ($cases as [$delivery, $documentAmount]) {
            $path = $this->build($delivery, $this->image('jpeg'), $documentAmount);

            foreach (['//w:body' => $this->documentXml($path), '/w:ftr' => $this->footerXml($path)] as $container => $xml) {
                $dom = new \DOMDocument;
                $dom->loadXML($xml);
                $xpath = new \DOMXPath($dom);
                $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');

                $last = $xpath->query($container.'/*[not(self::w:sectPr)][last()]')->item(0);
                $this->assertSame('p', $last->localName, "{$container} must end with a paragraph, not a table.");
                $this->assertSame('', trim($last->textContent));
                $this->assertSame('2', $xpath->evaluate('string(.//w:sz/@w:val)', $last), 'The closing paragraph is 1 pt.');
            }
        }
    }

    public function test_cards_are_narrower_than_their_column_so_borders_stay_inside_the_margin(): void
    {
        $path = $this->build($this->delivery(), $this->image('jpeg'), '900.50', true);

        $dom = new \DOMDocument;
        $dom->loadXML($this->documentXml($path));
        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');

        foreach (['Total en efectivo', 'IMPORTE DE ENTREGA', 'Cambio que dará el cliente'] as $label) {
            $card = $xpath->query('//w:tbl[w:tr[1]/w:tc[1]/w:p[1][normalize-space(.)="'.$label.'"]]')->item(0);
            $this->assertNotNull($card, "Card «{$label}» not found.");
            $column = $xpath->query('ancestor::w:tc[1]', $card)->item(0);

            $cardWidth = (int) $xpath->evaluate('string(./w:tblPr/w:tblW/@w:w)', $card);
            $columnWidth = (int) $xpath->evaluate('string(./w:tcPr/w:tcW/@w:w)', $column);
            $this->assertLessThanOrEqual($columnWidth - 180, $cardWidth, "Card «{$label}» must leave room on the right.");
        }
    }

    public function test_calibri_is_the_default_font(): void
    {
        $styles = $this->zipEntry($this->build($this->delivery(), $this->image('jpeg')), 'word/styles.xml');

        $this->assertStringContainsString('w:ascii="Calibri"', $styles);
        $this->assertStringNotContainsString('Arial', $styles);
    }

    public function test_the_header_date_uses_the_long_spanish_format(): void
    {
        $delivery = $this->delivery();
        $delivery->forceFill(['delivery_date' => '2026-12-01'])->save();

        $text = $this->documentText($this->build($delivery->fresh(), $this->image('jpeg')));

        $this->assertStringContainsString('Martes 01 de diciembre de 2026', $text);
    }

    public function test_signatures_are_in_the_footer_and_not_in_the_body_with_and_without_cash(): void
    {
        $cash = $this->build($this->delivery(), $this->image('jpeg'));
        $transfer = $this->build($this->splitDelivery('0.00', '10.00', '0.00', '0.00', []), $this->image('jpeg'), '0.00');

        foreach ([$cash, $transfer] as $path) {
            $footer = html_entity_decode(strip_tags($this->footerXml($path)), ENT_QUOTES | ENT_XML1);
            $body = $this->documentText($path);

            $this->assertStringContainsString('ENTREGA', $footer);
            $this->assertStringContainsString('RECIBE', $footer);
            $this->assertStringContainsString('SOL QUEZAL FLORES GÓMEZ', $footer);
            $this->assertDoesNotMatchRegularExpression('/^(ENTREGA|RECIBE)$/m', $body);
        }
    }

    public function test_the_denomination_table_lists_all_eleven_rows_with_quantities_and_totals(): void
    {
        $path = $this->build($this->delivery(), $this->image('png'));
        $rows = $this->tableRows($path, 'DENOMINACIÓN');

        $this->assertCount(12, $rows);
        $this->assertSame(['DENOMINACIÓN', 'CANTIDAD', 'TOTAL'], $rows[0]);
        $this->assertSame(
            [
                ['$1,000', '0', '$0.00'],
                ['$500', '1', '$500.00'],
                ['$200', '2', '$400.00'],
                ['$100', '0', '$0.00'],
                ['$50', '0', '$0.00'],
                ['$20', '0', '$0.00'],
                ['$10', '2', '$20.00'],
                ['$5', '0', '$0.00'],
                ['$2', '0', '$0.00'],
                ['$1', '0', '$0.00'],
                ['$0.50', '0', '$0.00'],
            ],
            array_slice($rows, 1),
        );
    }

    public function test_denomination_rows_with_a_quantity_are_highlighted_and_zero_rows_are_grey(): void
    {
        [$xpath, $table] = $this->tableNode($this->build($this->delivery(), $this->image('png')), 'DENOMINACIÓN');

        foreach ($xpath->query('./w:tr[1]/w:tc', $table) as $cell) {
            $this->assertSame('E6E6E6', $xpath->evaluate('string(./w:tcPr/w:shd/@w:fill)', $cell));
            $this->assertSame(1, $xpath->query('.//w:rPr/w:b', $cell)->length);
        }

        $row = fn (string $label): \DOMElement => $xpath->query('./w:tr[w:tc[1][normalize-space(.)="'.$label.'"]]', $table)->item(0);

        foreach ($xpath->query('./w:tc', $row('$500')) as $cell) {
            $this->assertSame('E6E6E6', $xpath->evaluate('string(./w:tcPr/w:shd/@w:fill)', $cell));
            $this->assertSame(1, $xpath->query('.//w:rPr/w:b', $cell)->length);
        }

        foreach ($xpath->query('./w:tc', $row('$1,000')) as $cell) {
            $this->assertSame('', $xpath->evaluate('string(./w:tcPr/w:shd/@w:fill)', $cell));
            $this->assertSame(0, $xpath->query('.//w:rPr/w:b', $cell)->length);
            $this->assertSame('808080', $xpath->evaluate('string(.//w:rPr/w:color/@w:val)', $cell));
        }

        $this->assertSame(0, $xpath->query('.//w:tcBorders/w:left|.//w:tcBorders/w:right', $table)->length);
    }

    public function test_cash_and_document_totals_are_labelled_below_the_table_and_signatures_carry_names(): void
    {
        $path = $this->build($this->delivery(), $this->image('jpeg'));
        $text = $this->documentText($path);

        $afterTable = substr($text, strpos($text, 'DENOMINACIÓN'));
        $this->assertMatchesRegularExpression('/^DESGLOSE DE EFECTIVO$/m', $text);
        $this->assertLessThan(strpos($text, 'DENOMINACIÓN'), strpos($text, 'DESGLOSE DE EFECTIVO'));
        $this->assertStringContainsString("Total en efectivo\n\$920.00", $afterTable);
        $this->assertStringContainsString("IMPORTE DE ENTREGA\n\$920.00", $afterTable);
        $this->assertLessThan(strpos($afterTable, 'IMPORTE DE ENTREGA'), strpos($afterTable, 'Total en efectivo'));

        $signatures = $this->tableRows($path, 'ENTREGA', true);
        $this->assertSame(['ENTREGA', '', 'RECIBE'], $signatures[0]);
        $this->assertSame(['SOL QUEZAL FLORES GÓMEZ', '', 'JUAN PÉREZ'], $signatures[1]);
    }

    public function test_document_prints_the_adjusted_amount_in_its_card_and_customer_change(): void
    {
        $path = $this->build(
            $this->delivery(),
            $this->image('jpeg'),
            '900.50',
            true,
        );
        $text = $this->documentText($path);

        // The statement shows the return, not the adjusted document amount (SPEC 34).
        $this->assertStringContainsString(
            'la cantidad de $920.00 (NOVECIENTOS VEINTE PESOS 00/100 M.N.)',
            $text,
        );
        $this->assertStringNotContainsString('$900.50 (', $text);
        $this->assertStringContainsString("Total en efectivo\n\$920.00", $text);
        $this->assertStringContainsString("IMPORTE DE ENTREGA\n\$900.50", $text);
        $this->assertStringContainsString("Cambio que dará el cliente\n\$19.50", $text);
        $this->assertLessThan(strpos($text, 'Cambio que dará el cliente'), strpos($text, 'IMPORTE DE ENTREGA'));
    }

    /** @return array<string, array{?string}> */
    public static function missingReceiverNames(): array
    {
        return ['null' => [null], 'blank' => ['   ']];
    }

    #[DataProvider('missingReceiverNames')]
    public function test_receiver_side_reads_nombre_y_firma_when_no_name_is_provided(?string $receivedBy): void
    {
        // The database rejects a blank name; the builder must still cope with one in memory.
        $delivery = $this->delivery(receivedBy: null);
        $delivery->received_by_name = $receivedBy;

        $path = $this->build($delivery, $this->image('jpeg'));

        $this->assertSame(['SOL QUEZAL FLORES GÓMEZ', '', 'Nombre y firma'], $this->tableRows($path, 'ENTREGA', true)[1]);

        [$xpath, $table] = $this->tableNode($path, 'ENTREGA', true);
        $this->assertSame('808080', $xpath->evaluate('string(./w:tr[2]/w:tc[3]//w:rPr/w:color/@w:val)', $table));
    }

    public function test_receiver_side_prints_the_captured_name_in_uppercase(): void
    {
        $path = $this->build($this->delivery(receivedBy: 'Juan Perez'), $this->image('jpeg'));
        $footer = html_entity_decode(strip_tags($this->footerXml($path)), ENT_QUOTES | ENT_XML1);

        $this->assertStringContainsString('JUAN PEREZ', $footer);
        $this->assertStringNotContainsString('Nombre y firma', $footer);
    }

    public function test_signatures_sit_under_a_solid_line_instead_of_underscores(): void
    {
        $path = $this->build($this->delivery(), $this->image('jpeg'));
        [$xpath, $table] = $this->tableNode($path, 'ENTREGA', true);

        foreach ([1, 3] as $column) {
            $border = "./w:tr[1]/w:tc[{$column}]/w:tcPr/w:tcBorders/w:top";
            $this->assertSame('6', $xpath->evaluate("string({$border}/@w:sz)", $table));
            $this->assertSame('000000', $xpath->evaluate("string({$border}/@w:color)", $table));
            $this->assertSame(1, $xpath->query("./w:tr[1]/w:tc[{$column}]//w:rPr/w:b", $table)->length);
        }

        $this->assertSame(0, $xpath->query('./w:tr[1]/w:tc[2]/w:tcPr/w:tcBorders', $table)->length);
        $this->assertStringNotContainsString('____', $this->footerXml($path));
        $this->assertStringNotContainsString('____', $this->documentXml($path));
    }

    public function test_week_range_across_years_shows_both_years(): void
    {
        $path = $this->build(
            $this->delivery(weekStart: '2025-12-29', weekEnd: '2026-01-04'),
            $this->image('jpeg'),
        );

        $this->assertStringContainsString(
            '29 DE DICIEMBRE DE 2025 AL 04 DE ENERO DE 2026',
            $this->documentText($path),
        );
    }

    public function test_special_characters_in_names_are_escaped(): void
    {
        $path = $this->build(
            $this->delivery(deliveredBy: 'Pérez & Hijos <S.A.>'),
            $this->image('jpeg'),
        );

        $this->assertStringContainsString('PÉREZ & HIJOS <S.A.>', $this->documentText($path));
    }

    public function test_jpeg_and_png_images_are_embedded_with_their_original_format(): void
    {
        foreach (['jpeg' => 'jpg', 'png' => 'png'] as $type => $extension) {
            $path = $this->build($this->delivery(), $this->image($type));

            $media = $this->mediaEntries($path);
            $this->assertCount(1, $media, $type);
            $this->assertStringEndsWith('.'.$extension, $media[0], $type);
        }
    }

    public function test_webp_is_converted_to_png_without_touching_the_original(): void
    {
        $original = $this->image('webp');
        $originalHash = hash_file('sha256', $original);

        $path = $this->build($this->delivery(), $original);

        $media = $this->mediaEntries($path);
        $this->assertCount(1, $media);
        $this->assertStringEndsWith('.png', $media[0]);
        $this->assertSame($originalHash, hash_file('sha256', $original));
        $this->assertFileExists($original);
    }

    public function test_large_images_are_scaled_proportionally_to_fit_the_page(): void
    {
        $path = $this->build($this->delivery(), $this->image('jpeg', 3000, 2000));

        preg_match('/<v:shape [^>]*style="width:(\d+)pt; height:(\d+)pt/', $this->documentXml($path), $match);

        $this->assertNotEmpty($match);
        $width = (int) $match[1];
        $height = (int) $match[2];
        $this->assertEqualsWithDelta(3 / 2, $width / $height, 0.02);
        $this->assertLessThanOrEqual(300, $width);
        $this->assertLessThanOrEqual(160, $height);
    }

    public function test_the_image_sits_in_a_grey_panel_and_keeps_the_spec_29_scale(): void
    {
        $dom = new \DOMDocument;
        $dom->loadXML($this->documentXml($this->build($this->delivery(), $this->image('png', 2000, 1000))));
        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
        $xpath->registerNamespace('v', 'urn:schemas-microsoft-com:vml');

        $shapes = $xpath->query('//v:shape');
        $this->assertCount(1, $shapes);

        $cell = $xpath->query('ancestor::w:tc[1]', $shapes->item(0))->item(0);
        $this->assertNotNull($cell, 'The image must be inside a table cell.');
        $this->assertSame('F2F2F2', $xpath->evaluate('string(./w:tcPr/w:shd/@w:fill)', $cell));
        $this->assertStringContainsString('width:300pt; height:150pt', $shapes->item(0)->getAttribute('style'));

        $table = $xpath->query('ancestor::w:tbl[1]', $cell)->item(0);
        $this->assertSame('BFBFBF', $xpath->evaluate('string(./w:tblPr/w:tblBorders/w:top/@w:color)', $table));
        $this->assertSame('4', $xpath->evaluate('string(./w:tblPr/w:tblBorders/w:top/@w:sz)', $table));
    }

    public function test_an_unreadable_image_fails_and_leaves_no_temporary_documents(): void
    {
        $before = glob(sys_get_temp_dir().'/tpvs-delivery-*') ?: [];
        $broken = $this->temporary('broken-');
        file_put_contents($broken, 'not an image');

        try {
            $this->builder()->build($this->delivery(), $broken, '920.00', false);
            $this->fail('A RuntimeException was expected.');
        } catch (RuntimeException) {
            $this->assertSame($before, glob(sys_get_temp_dir().'/tpvs-delivery-*') ?: []);
        }
    }

    public function test_building_does_not_modify_the_delivery_or_record(): void
    {
        $delivery = $this->delivery();
        $updatedAt = $delivery->fresh()->updated_at;
        $recordUpdatedAt = $delivery->record->fresh()->updated_at;

        $this->build($delivery, $this->image('jpeg'));

        $this->assertEquals($updatedAt, $delivery->fresh()->updated_at);
        $this->assertEquals($recordUpdatedAt, $delivery->record->fresh()->updated_at);
        $this->assertSame(3, DeliveryCashDenomination::query()->count());
    }

    public function test_the_return_split_table_comes_first_and_shows_only_the_extra_commission(): void
    {
        // Pre-SPEC 28 delivery: all cash, no extra commission.
        $rows = $this->tableRows($this->build($this->delivery(), $this->image('jpeg')), 'TIPO');

        $this->assertSame([
            ['TIPO', 'SOLICITADO', 'COMISIÓN', 'RETORNO'],
            ['Transferencia', '$0.00', '$0.00', '$0.00'],
            ['Efectivo', '$920.00', '0.00% · $0.00', '$920.00'],
            ['TOTAL', '$920.00', '$0.00', '$920.00'],
        ], $rows);
    }

    public function test_the_return_split_section_has_a_titled_header_and_the_new_table_style(): void
    {
        $path = $this->build($this->delivery(), $this->image('jpeg'));
        $text = $this->documentText($path);

        $this->assertMatchesRegularExpression('/^FORMA DE ENTREGA$/m', $text);
        $this->assertMatchesRegularExpression('/^Mismos que se entregan de la siguiente manera:$/m', $text);
        $this->assertLessThan(strpos($text, 'TIPO'), strpos($text, 'FORMA DE ENTREGA'));

        [$xpath, $table] = $this->tableNode($path, 'TIPO');
        $w = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

        $this->assertSame(0, $xpath->query('./w:tblPr/w:tblBorders/*[not(@w:val="none" or @w:val="nil")]', $table)->length);
        $this->assertSame(0, $xpath->query('.//w:tcBorders/w:left|.//w:tcBorders/w:right', $table)->length);

        foreach ($xpath->query('./w:tr[1]/w:tc', $table) as $cell) {
            $this->assertSame('E6E6E6', $xpath->evaluate('string(./w:tcPr/w:shd/@w:fill)', $cell));
            $this->assertSame(1, $xpath->query('.//w:rPr/w:b', $cell)->length);
        }

        foreach ($xpath->query('./w:tr[position() > 1 and position() < last()]', $table) as $row) {
            $cells = $row->getElementsByTagNameNS($w, 'tc');
            $this->assertSame('BFBFBF', $xpath->evaluate('string(./w:tcPr/w:tcBorders/w:bottom/@w:color)', $cells->item(0)));
            $this->assertSame(0, $xpath->query('.//w:rPr/w:b', $cells->item(0))->length);
            $this->assertSame(0, $xpath->query('.//w:rPr/w:b', $cells->item(1))->length, 'SOLICITADO is not bold.');
            $this->assertSame(0, $xpath->query('.//w:rPr/w:b', $cells->item(2))->length, 'COMISIÓN is not bold.');
            $this->assertSame(1, $xpath->query('.//w:rPr/w:b', $cells->item(3))->length, 'RETORNO is bold.');
        }

        $totalCells = $xpath->query('./w:tr[last()]/w:tc', $table);
        $this->assertSame('TOTAL', trim($totalCells->item(0)->textContent));
        foreach ($totalCells as $cell) {
            $this->assertSame('E6E6E6', $xpath->evaluate('string(./w:tcPr/w:shd/@w:fill)', $cell));
            $this->assertSame(1, $xpath->query('.//w:rPr/w:b', $cell)->length);
        }
    }

    public function test_the_split_table_shows_the_requested_cash_as_the_base_in_the_pdf_case(): void
    {
        // DeliveryReceipt.pdf: 5236.00 return, 2636.00 requested at 0.80% → 2600.00 transfer, 21.09 commission, 2614.91 cash.
        $delivery = $this->createDelivery(
            ['year' => 2026, 'week_start_date' => '2026-11-16', 'week_end_date' => '2026-11-22', 'commission' => '0.00', 'return_amount' => '5236.00'],
            [
                'delivery_date' => '2026-12-01',
                'delivered_by_name' => 'Test Editor',
                'received_by_name' => null,
                'prepared_return_amount' => '5236.00',
                'requested_cash_amount' => '2636.00',
                'cash_commission_percentage' => '0.80',
                'cash_commission' => '21.09',
                'cash_amount' => '2614.91',
            ],
            [['500.00', 5], ['200.00', 1]],
        );

        $path = $this->build($delivery, $this->image('jpeg'), '2614.00', true);

        $this->assertSame([
            ['TIPO', 'SOLICITADO', 'COMISIÓN', 'RETORNO'],
            ['Transferencia', '$2,600.00', '$0.00', '$2,600.00'],
            ['Efectivo', '$2,636.00', '0.80% · $21.09', '$2,614.91'],
            // Sum of the column, not the rounded amount in the statement (SPEC 32).
            ['TOTAL', '$5,236.00', '$21.09', '$5,214.91'],
        ], $this->tableRows($path, 'TIPO'));
        // The statement shows the RETURN total with its cents, not the rounded document amount (SPEC 34).
        $this->assertStringContainsString(
            'la cantidad de $5,214.91 (CINCO MIL DOSCIENTOS CATORCE PESOS 91/100 M.N.)',
            $this->documentText($path),
        );
        $this->assertStringNotContainsString('$5,214.00', $this->documentText($path));
    }

    public function test_the_statement_shows_the_return_with_cents_when_the_document_amount_is_rounded(): void
    {
        // 900.21 return, all cash; the breakdown was rounded up to a 901.00 document amount.
        $delivery = $this->createDelivery(
            ['commission' => '0.00', 'return_amount' => '900.21'],
            [
                'delivery_date' => '2026-07-08',
                'delivered_by_name' => 'Sol Quezal Flores Gómez',
                'prepared_return_amount' => '900.21',
                'requested_cash_amount' => '900.21',
                'cash_commission_percentage' => '0.00',
                'cash_commission' => '0.00',
                'cash_amount' => '900.21',
            ],
            [['500.00', 1], ['200.00', 2], ['1.00', 1]],
        );

        $path = $this->build($delivery, $this->image('jpeg'), '901.00');
        $text = $this->documentText($path);

        $this->assertStringContainsString('la cantidad de $900.21 (NOVECIENTOS PESOS 21/100 M.N.)', $text);
        $this->assertStringNotContainsString('$901.00 (', $text);
        $this->assertStringContainsString("IMPORTE DE ENTREGA\n\$901.00", $text);
        // The statement and the RETURN cell of the TOTAL row print the same amount.
        $this->assertSame('$900.21', array_slice($this->tableRows($path, 'TIPO'), -1)[0][3]);
    }

    public function test_mixed_split_prints_transfer_plus_document_amount_and_both_tables(): void
    {
        // 200.00 return, 100.00 requested at 10% → 100.00 transfer, 10.00 commission, 90.00 cash.
        $delivery = $this->splitDelivery('100.00', '10.00', '10.00', '90.00', [['50.00', 1], ['20.00', 2]]);

        $path = $this->build($delivery, $this->image('jpeg'), '90.00');
        $text = $this->documentText($path);

        $this->assertStringContainsString(
            'la cantidad de $190.00 ('.app(MoneyToWordsService::class)->convert('190.00').')',
            $text,
        );
        $this->assertSame([
            ['TIPO', 'SOLICITADO', 'COMISIÓN', 'RETORNO'],
            ['Transferencia', '$100.00', '$0.00', '$100.00'],
            ['Efectivo', '$100.00', '10.00% · $10.00', '$90.00'],
            ['TOTAL', '$200.00', '$10.00', '$190.00'],
        ], $this->tableRows($path, 'TIPO'));
        $this->assertSame(['DENOMINACIÓN', 'CANTIDAD', 'TOTAL'], $this->tableRows($path, 'DENOMINACIÓN')[0]);
        $this->assertLessThan(strpos($text, 'DENOMINACIÓN'), strpos($text, 'TIPO'));
        $this->assertStringContainsString("Total en efectivo\n\$90.00", $text);
        $this->assertStringContainsString("IMPORTE DE ENTREGA\n\$90.00", $text);
    }

    public function test_all_transfer_prints_the_cash_section_in_zeros(): void
    {
        $delivery = $this->splitDelivery('0.00', '10.00', '0.00', '0.00', []);

        $path = $this->build($delivery, $this->image('jpeg'), '0.00');
        $text = $this->documentText($path);

        $this->assertStringContainsString(
            'la cantidad de $200.00 ('.app(MoneyToWordsService::class)->convert('200.00').')',
            $text,
        );
        $this->assertSame([
            ['TIPO', 'SOLICITADO', 'COMISIÓN', 'RETORNO'],
            ['Transferencia', '$200.00', '$0.00', '$200.00'],
            ['Efectivo', '$0.00', '10.00% · $0.00', '$0.00'],
            ['TOTAL', '$200.00', '$0.00', '$200.00'],
        ], $this->tableRows($path, 'TIPO'));
        $this->assertMatchesRegularExpression('/^DESGLOSE DE EFECTIVO$/m', $text);

        $rows = $this->tableRows($path, 'DENOMINACIÓN');
        $this->assertCount(12, $rows);
        $this->assertSame(
            ['$1,000', '$500', '$200', '$100', '$50', '$20', '$10', '$5', '$2', '$1', '$0.50'],
            array_column(array_slice($rows, 1), 0),
        );
        foreach (array_slice($rows, 1) as $row) {
            $this->assertSame(['0', '$0.00'], array_slice($row, 1));
        }

        [$xpath, $table] = $this->tableNode($path, 'DENOMINACIÓN');
        $this->assertSame(0, $xpath->query('./w:tr[position() > 1]//w:rPr/w:b', $table)->length);
        $this->assertSame(0, $xpath->query('./w:tr[position() > 1]//w:shd', $table)->length);

        $this->assertStringContainsString("Total en efectivo\n\$0.00", $text);
        $this->assertStringContainsString("IMPORTE DE ENTREGA\n\$0.00", $text);
        $this->assertStringNotContainsString('Cambio que dará el cliente', $text);
        $this->assertStringNotContainsString('Efectivo bruto', $text);
        $this->assertSame(['ENTREGA', '', 'RECIBE'], $this->tableRows($path, 'ENTREGA', true)[0]);
    }

    private function delivery(
        string $deliveredBy = 'Sol Quezal Flores Gómez',
        ?string $receivedBy = 'Juan Pérez',
        string $weekStart = '2026-09-07',
        string $weekEnd = '2026-09-13',
    ): Delivery {
        return $this->createDelivery(
            ['year' => 2026, 'week_start_date' => $weekStart, 'week_end_date' => $weekEnd],
            ['delivery_date' => '2026-07-08', 'delivered_by_name' => $deliveredBy, 'received_by_name' => $receivedBy],
        );
    }

    /**
     * A 200.00-return Delivery with the given split.
     *
     * @param  list<array{0: string, 1: int}>  $denominations
     */
    private function splitDelivery(
        string $requestedCash,
        string $percentage,
        string $commission,
        string $cash,
        array $denominations,
    ): Delivery {
        return $this->createDelivery(
            [
                'year' => 2026,
                'week_start_date' => '2026-09-07',
                'week_end_date' => '2026-09-13',
                'commission' => '0.00',
                'return_amount' => '200.00',
            ],
            [
                'delivery_date' => '2026-07-08',
                'delivered_by_name' => 'Sol Quezal Flores Gómez',
                'received_by_name' => 'Juan Pérez',
                'prepared_return_amount' => '200.00',
                'requested_cash_amount' => $requestedCash,
                'cash_commission_percentage' => $percentage,
                'cash_commission' => $commission,
                'cash_amount' => $cash,
            ],
            $denominations,
        );
    }

    private function builder(): DeliveryDocumentBuilder
    {
        return $this->app->make(DeliveryDocumentBuilder::class);
    }

    private function build(
        Delivery $delivery,
        string $imagePath,
        string $documentReturnAmount = '920.00',
        bool $customerWillGiveChange = false,
    ): string {
        $path = $this->builder()->build($delivery, $imagePath, $documentReturnAmount, $customerWillGiveChange);
        $this->cleanup[] = $path;

        return $path;
    }

    private function image(string $type, int $width = 320, int $height = 200): string
    {
        $canvas = imagecreatetruecolor($width, $height);
        imagefilledrectangle($canvas, 0, 0, $width, $height, imagecolorallocate($canvas, 40, 120, 200));

        $path = $this->temporary('image-').'.'.$type;
        match ($type) {
            'jpeg' => imagejpeg($canvas, $path),
            'png' => imagepng($canvas, $path),
            'webp' => imagewebp($canvas, $path),
        };
        imagedestroy($canvas);

        return $path;
    }

    private function temporary(string $prefix): string
    {
        $path = tempnam(sys_get_temp_dir(), $prefix);
        $this->cleanup[] = $path;

        return $path;
    }

    private function documentXml(string $path): string
    {
        return $this->zipEntry($path, 'word/document.xml');
    }

    /**
     * Texts of the bold runs in the body paragraph that starts with $startsWith.
     *
     * @return list<string>
     */
    private function boldRunsOfParagraph(string $path, string $startsWith): array
    {
        $dom = new \DOMDocument;
        $dom->loadXML($this->documentXml($path));
        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');

        $paragraphs = array_values(array_filter(
            iterator_to_array($xpath->query('//w:body//w:p')),
            fn (\DOMNode $paragraph): bool => str_starts_with($paragraph->textContent, $startsWith),
        ));
        $this->assertCount(1, $paragraphs, "Expected exactly one paragraph starting with \"{$startsWith}\".");

        $bold = [];
        foreach ($xpath->query('./w:r[w:rPr/w:b[not(@w:val="0")]]', $paragraphs[0]) as $run) {
            $bold[] = $run->textContent;
        }

        return $bold;
    }

    private function zipEntry(string $path, string $name): string
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path) === true, 'The result must be a valid zip/docx file.');
        $xml = $zip->getFromName($name);
        $zip->close();

        $this->assertIsString($xml, "The document must contain {$name}.");

        return $xml;
    }

    private function documentText(string $path): string
    {
        $xml = preg_replace('/<\/w:p>/', "\n", $this->documentXml($path));

        return html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1);
    }

    /** @return list<list<string>> */
    private function footerXml(string $path): string
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path) === true, 'The result must be a valid zip/docx file.');

        $xml = '';
        for ($i = 0; $i < $zip->numFiles; $i++) {
            if (preg_match('#^word/footer\d*\.xml$#', $zip->getNameIndex($i))) {
                $xml = $zip->getFromIndex($i);
                break;
            }
        }
        $zip->close();

        $this->assertNotSame('', $xml, 'The document must contain a footer.');

        return $xml;
    }

    /**
     * Rows of the table whose first cell reads $firstCell. Tables are found by
     * that text, not by position, because layout tables shift the indexes.
     * Only the table's own rows and cells are returned, never nested ones.
     *
     * @return list<list<string>>
     */
    private function tableRows(string $path, string $firstCell, bool $inFooter = false): array
    {
        [$xpath, $table] = $this->tableNode($path, $firstCell, $inFooter);

        $rows = [];
        foreach ($xpath->query('./w:tr', $table) as $row) {
            $cells = [];
            foreach ($xpath->query('./w:tc', $row) as $cell) {
                $cells[] = $cell->textContent;
            }
            $rows[] = $cells;
        }

        return $rows;
    }

    /**
     * The only table whose first cell reads $firstCell, with an XPath bound to
     * the `w` namespace.
     *
     * @return array{0: \DOMXPath, 1: \DOMElement}
     */
    private function tableNode(string $path, string $firstCell, bool $inFooter = false): array
    {
        $dom = new \DOMDocument;
        $dom->loadXML($inFooter ? $this->footerXml($path) : $this->documentXml($path));
        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');

        $matches = [];
        foreach ($xpath->query('//w:tbl') as $table) {
            $cell = $xpath->query('./w:tr[1]/w:tc[1]', $table)->item(0);
            if ($cell !== null && trim($cell->textContent) === $firstCell) {
                $matches[] = $table;
            }
        }

        $this->assertCount(1, $matches, "Expected exactly one table whose first cell is \"{$firstCell}\".");

        return [$xpath, $matches[0]];
    }

    /** @return list<string> */
    private function mediaEntries(string $path): array
    {
        $zip = new ZipArchive;
        $zip->open($path);
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (str_starts_with($name, 'word/media/')) {
                $entries[] = $name;
            }
        }
        $zip->close();

        return $entries;
    }
}
