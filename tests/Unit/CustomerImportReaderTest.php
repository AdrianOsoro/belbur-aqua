<?php

namespace Tests\Unit;

use App\Imports\Customers\FinancialSourceNormalizer;
use App\Imports\Customers\Readers\CustomerSourceReader;
use App\Imports\Customers\Readers\ReaderMemoryBudget;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\CustomerImportFixture;
use ZipArchive;

/** Plain PHPUnit only: no application bootstrap, database, real workbook, or operational writes. */
final class CustomerImportReaderTest extends TestCase
{
    private Container $previousContainer;

    private mixed $previousFacadeApplication;

    private Repository $config;

    /** @var list<string> */
    private array $temporaryPaths = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $this->previousFacadeApplication = Facade::getFacadeApplication();
        $container = new Container;
        $this->config = new Repository;
        $container->instance('config', $this->config);
        $container->instance('validator', new Factory(new Translator(new ArrayLoader, 'en'), $container));
        Container::setInstance($container);
        Facade::clearResolvedInstance('validator');
        Facade::setFacadeApplication($container);
        self::assertFalse($container->bound('db'));
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstance('validator');
        Facade::setFacadeApplication($this->previousFacadeApplication);
        Container::setInstance($this->previousContainer);
        foreach ($this->temporaryPaths as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        parent::tearDown();
    }

    public static function formats(): array
    {
        return [['csv'], ['xlsx']];
    }

    #[DataProvider('formats')]
    public function test_shared_synthetic_fixtures_preserve_text_and_default_headers(string $format): void
    {
        $file = CustomerImportFixture::{$format}([[
            'CustomerID' => '0000123', 'Name' => 'Synthetic & Example',
            'Phone' => '000001234567', 'MeterNo' => '001E05',
            'OpeningReading' => '12345678901234567890.000100',
            'OpeningArrears' => '99999999999999999999.123456789',
            'Address' => 'Synthetic unit, not a real address',
        ]]);
        $result = $this->read($file, $format);

        self::assertSame(['sheet', 'header_row', 'rows'], array_keys($result));
        self::assertSame('Customers', $result['sheet']);
        self::assertSame(1, $result['header_row']);
        self::assertCount(1, $result['rows']);
        $row = $result['rows'][0];
        self::assertSame(2, $row['row_number']);
        self::assertSame(CustomerSourceReader::HEADERS, array_keys($row['values']));
        self::assertSame('0000123', $row['values']['CustomerID']);
        self::assertSame('000001234567', $row['values']['Phone']);
        self::assertSame('001E05', $row['values']['MeterNo']);
        self::assertSame('Synthetic & Example', $row['values']['Name']);
        self::assertSame('12345678901234567890.000100', $row['values']['OpeningReading']);
        self::assertSame('99999999999999999999.123456789', $row['values']['OpeningArrears']);
        self::assertSame('text', $row['types']['CustomerID']);
        self::assertNull($row['values']['ConnectionDate']);
    }

    #[DataProvider('formats')]
    public function test_minimal_headers_do_not_invent_connection_dates_or_other_columns(string $format): void
    {
        $file = CustomerImportFixture::{$format}([['0001', 'Synthetic']], ['CustomerID', 'Name']);
        $row = $this->read($file, $format)['rows'][0];
        self::assertSame(['CustomerID' => '0001', 'Name' => 'Synthetic'], $row['values']);
        self::assertSame(['CustomerID' => 'text', 'Name' => 'text'], $row['types']);
    }

    public function test_utf8_bom_multiline_csv_preserves_physical_row_numbers_and_source_text(): void
    {
        $file = $this->upload("\xEF\xBB\xBFCustomerID,Name,Address\r\n\r\n0007,\"Synthetic\r\nName\",\"Unit, 4\"\r\n\r\n0008,Second,Test\r\n", 'csv');
        $result = $this->read($file, 'csv');
        self::assertSame([3, 6], array_column($result['rows'], 'row_number'));
        self::assertSame("Synthetic\r\nName", $result['rows'][0]['values']['Name']);
        self::assertSame('Unit, 4', $result['rows'][0]['values']['Address']);
    }

    public function test_csv_google_export_header_row_three_and_helper_only_rows(): void
    {
        $file = $this->upload("Synthetic template\n\nCustomerID,Name,FormLabel\n0001,Synthetic,=ROW()\n\n,,=ROW()\n,,\n\n", 'csv');
        $result = $this->read($file, 'csv');
        self::assertSame(3, $result['header_row']);
        self::assertSame([4], array_column($result['rows'], 'row_number'));
        self::assertSame(['CustomerID' => '0001', 'Name' => 'Synthetic'], $result['rows'][0]['values']);
    }

    public function test_csv_formulas_are_flagged_without_evaluation_but_scientific_text_stays_text(): void
    {
        $file = CustomerImportFixture::csv([
            ['1.234E+20', '=1+1', '  =SUM(1)', '=ROW()'],
            ['0002', 'Synthetic', "'=1+1", '=ROW()'],
        ], ['CustomerID', 'Name', 'MeterNo', 'FormLabel']);
        $rows = $this->read($file, 'csv')['rows'];
        self::assertSame('1.234E+20', $rows[0]['values']['CustomerID']);
        self::assertSame('text', $rows[0]['types']['CustomerID']);
        self::assertSame('=1+1', $rows[0]['values']['Name']);
        self::assertSame('formula', $rows[0]['types']['Name']);
        self::assertSame('formula', $rows[0]['types']['MeterNo']);
        self::assertSame('text', $rows[1]['types']['MeterNo']);
    }

    public function test_xlsx_selects_customers_not_form_and_preserves_sparse_physical_rows(): void
    {
        $workbook = '<workbook xmlns="'.$this->mainNamespace().'" xmlns:r="'.$this->officeNamespace().'"><sheets><sheet name="Form" sheetId="1" r:id="form"/><sheet name="Customers" sheetId="2" r:id="customers"/></sheets></workbook>';
        $relations = $this->relationships([
            ['form', 'worksheet', 'worksheets/form.xml'],
            ['customers', 'worksheet', 'worksheets/sheet1.xml'],
            ['styles', 'styles', 'styles.xml'],
        ]);
        $file = $this->workbook([
            1 => [$this->text('A1', 'Synthetic template')],
            3 => $this->headers(3, ['CustomerID', 'Name', 'FormLabel']),
            4 => [$this->text('A4', '0001'), $this->text('B4', 'Synthetic')],
            5 => [],
            6 => [$this->text('A6', '0002'), $this->text('B6', 'Second')],
            8 => ['<c r="C8"><f>ROW()</f><v>8</v></c>'],
        ], [
            'xl/workbook.xml' => $workbook,
            'xl/_rels/workbook.xml.rels' => $relations,
            'xl/worksheets/form.xml' => $this->worksheet('<row r="1">'.$this->text('A1', 'Not customer data').'</row>'),
        ]);
        $result = $this->read($file, 'xlsx');
        self::assertSame(3, $result['header_row']);
        self::assertSame([4, 6], array_column($result['rows'], 'row_number'));
        self::assertSame('0001', $result['rows'][0]['values']['CustomerID']);
        self::assertArrayNotHasKey('FormLabel', $result['rows'][0]['types']);
    }

    public function test_financial_worksheet_cells_are_read_losslessly_and_normalized_without_formula_evaluation(): void
    {
        $workbook = '<workbook xmlns="'.$this->mainNamespace().'" xmlns:r="'.$this->officeNamespace().'">'
            .'<sheets><sheet name="Customers" sheetId="1" r:id="customers"/><sheet name="Payments_Log" sheetId="2" r:id="payments"/></sheets></workbook>';
        $relations = $this->relationships([
            ['customers', 'worksheet', 'worksheets/sheet1.xml'],
            ['payments', 'worksheet', 'worksheets/sheet2.xml'],
            ['styles', 'styles', 'styles.xml'],
        ]);
        $paymentSheet = $this->worksheet(
            '<row r="1">'.$this->text('A1', 'Historical payments').'</row>'
            .'<row r="3">'.implode('', $this->headers(3, ['CustomerID', 'BillMonth', 'AmountPaid', 'MpesaRef', 'PaymentDate'])).'</row>'
            .'<row r="4">'.$this->text('A4', '00042').$this->text('B4', '2026-09').$this->number('C4', '9007199254740993.25')
            .$this->text('D4', 'SYNTHETIC-REF').'<c r="E4"><f>DATE(2026,9,1)</f><v>2026-09-01</v></c></row>'
        );
        $file = $this->workbook([1 => $this->headers(1)], [
            'xl/workbook.xml' => $workbook,
            'xl/_rels/workbook.xml.rels' => $relations,
            'xl/worksheets/sheet2.xml' => $paymentSheet,
        ]);
        $reader = new CustomerSourceReader;
        self::assertSame(['Payments_Log'], $reader->availableFinancialWorksheets($file->getPathname()));
        $source = $reader->readFinancialWorksheet($file->getPathname(), 'Payments_Log');

        $normalized = (new FinancialSourceNormalizer)->normalize($source['sheet'], $source['rows']);

        self::assertSame('Payments_Log', $source['sheet']);
        self::assertSame(3, $normalized['header_row']);
        self::assertSame('00042', $normalized['rows'][0]['values']['CustomerID']);
        self::assertSame('9007199254740993.25', $normalized['rows'][0]['values']['AmountPaid']);
        self::assertSame('=DATE(2026,9,1)', $normalized['rows'][0]['values']['PaymentDate']);
        self::assertContains('FORMULA_CELL:PaymentDate', $normalized['rows'][0]['issues']);
    }

    public function test_long_source_form_label_header_is_ignored_without_importing_its_formula(): void
    {
        $headers = ['CustomerID', 'Name', 'FormLabel (used by Form + script — do not edit)'];
        foreach (['csv', 'xlsx'] as $format) {
            $file = CustomerImportFixture::{$format}([
                ['SYNTHETIC-HELPER', 'Synthetic helper customer', '=A2&B2'],
                [null, null, '=IF(A3="","",A3)'],
            ], $headers);
            $result = $this->read($file, $format);
            self::assertCount(1, $result['rows']);
            self::assertSame(['CustomerID', 'Name'], array_keys($result['rows'][0]['values']));
        }
        $file = CustomerImportFixture::csv([], ['CustomerID', 'Name', 'FormLabel', $headers[2]]);
        $this->assertFatal($file, 'csv');
    }

    public function test_ignored_formatted_sheets_do_not_consume_the_customer_scan_limit(): void
    {
        $customerRows = [3 => $this->headers(3)];
        for ($index = 0; $index < 112; $index++) {
            $number = $index + 4;
            $customerRows[$number] = [$this->text('A'.$number, 'SYNTHETIC-'.$index), $this->text('B'.$number, 'Synthetic customer')];
        }
        // Twenty unrelated 1,000-row sheets exceed the default customer scan limit in aggregate.
        $result = $this->read($this->multiSheetWorkbook($customerRows), 'xlsx');
        self::assertSame(3, $result['header_row']);
        self::assertCount(112, $result['rows']);
        self::assertSame(4, $result['rows'][0]['row_number']);
        self::assertSame(115, $result['rows'][111]['row_number']);
    }

    public function test_ignored_sheet_width_and_row_coordinates_do_not_use_customer_limits(): void
    {
        $this->config->set('customer-imports.max_scanned_rows', 4);
        $this->config->set('customer-imports.max_columns', 2);
        $result = $this->read($this->multiSheetWorkbook([
            3 => $this->headers(3),
            4 => [$this->text('A4', 'SYNTHETIC-1'), $this->text('B4', 'Synthetic customer')],
        ], ignoredSheets: 1, formattedRows: 5, wide: true), 'xlsx');
        self::assertSame(3, $result['header_row']);
        self::assertSame([4], array_column($result['rows'], 'row_number'));
    }

    public function test_selected_customer_row_limit_still_applies_in_a_multisheet_workbook(): void
    {
        $this->config->set('customer-imports.max_scanned_rows', 4);
        $this->assertFatal($this->multiSheetWorkbook([
            3 => $this->headers(3),
            5 => [$this->text('A5', 'SYNTHETIC-1'), $this->text('B5', 'Synthetic customer')],
        ], ignoredSheets: 1, formattedRows: 5), 'xlsx');
    }

    public function test_selected_customer_column_limit_counts_blank_cells_in_a_multisheet_workbook(): void
    {
        $this->config->set('customer-imports.max_columns', 2);
        $this->assertFatal($this->multiSheetWorkbook([
            3 => $this->headers(3),
            4 => [$this->text('A4', 'SYNTHETIC-1'), $this->text('B4', 'Synthetic customer'), '<c r="C4"/>'],
        ], ignoredSheets: 1, formattedRows: 5, wide: true), 'xlsx');
    }

    public function test_raw_numeric_tokens_are_lossless_including_scientific_notation(): void
    {
        $headers = ['CustomerID', 'Name', 'MeterNo', 'OpeningReading', 'OpeningArrears'];
        $file = $this->workbook([
            1 => $this->headers(1, $headers),
            2 => [
                $this->number('A2', '0000123456789012345678901234567890'),
                $this->text('B2', 'Synthetic'),
                $this->number('C2', '1.2345678901234567890123456789E+30'),
                $this->number('D2', '123456789012345678901234567890.0000100'),
                $this->number('E2', '999999999999999999999999999999.1234567890123456789'),
            ],
        ]);
        $row = $this->read($file, 'xlsx')['rows'][0];
        self::assertSame('0000123456789012345678901234567890', $row['values']['CustomerID']);
        self::assertSame('1.2345678901234567890123456789E+30', $row['values']['MeterNo']);
        self::assertSame('123456789012345678901234567890.0000100', $row['values']['OpeningReading']);
        self::assertSame('999999999999999999999999999999.1234567890123456789', $row['values']['OpeningArrears']);
        self::assertSame('number', $row['types']['CustomerID']);
        self::assertSame('number', $row['types']['OpeningArrears']);
    }

    public function test_formula_and_error_cells_survive_for_row_level_validation_not_cached_results(): void
    {
        $file = $this->workbook([
            1 => $this->headers(1, ['CustomerID', 'Name', 'OpeningArrears', 'FormLabel']),
            2 => [$this->text('A2', '0001'), '<c r="B2" t="str"><f>"Synthetic"</f><v>Cached name</v></c>', '<c r="C2" t="e"><v>#VALUE!</v></c>'],
            3 => ['<c r="C3"><f t="shared" si="0"/><v>42</v></c>'],
            4 => ['<c r="D4"><f>HYPERLINK("https://synthetic.invalid", "helper")</f><v>4</v></c>'],
            5 => [$this->text('A5', '0005'), $this->text('B5', '=literal text'), '<c r="C5" t="b"><v>1</v></c>'],
        ]);
        $rows = $this->read($file, 'xlsx')['rows'];
        self::assertSame([2, 3, 5], array_column($rows, 'row_number'));
        self::assertSame('="Synthetic"', $rows[0]['values']['Name']);
        self::assertSame('formula', $rows[0]['types']['Name']);
        self::assertSame('#VALUE!', $rows[0]['values']['OpeningArrears']);
        self::assertSame('error', $rows[0]['types']['OpeningArrears']);
        self::assertSame('=', $rows[1]['values']['OpeningArrears']);
        self::assertSame('formula', $rows[1]['types']['OpeningArrears']);
        self::assertSame('text', $rows[2]['types']['Name']);
        self::assertSame('error', $rows[2]['types']['OpeningArrears']);
    }

    public function test_empty_error_cells_still_produce_row_level_errors_and_cannot_be_headers(): void
    {
        $file = $this->workbook([
            1 => $this->headers(1, ['CustomerID', 'Name', 'OpeningArrears', 'FormLabel']),
            2 => [$this->text('A2', '1'), $this->text('B2', 'Synthetic'), '<c r="C2" t="e"/>'],
            3 => ['<c r="C3" t="e"><v/></c>'],
            4 => ['<c r="D4" t="e"/>'],
        ]);
        $rows = $this->read($file, 'xlsx')['rows'];
        self::assertSame([2, 3], array_column($rows, 'row_number'));
        self::assertSame('error', $rows[0]['types']['OpeningArrears']);
        self::assertNull($rows[0]['values']['OpeningArrears']);
        self::assertSame('error', $rows[1]['types']['OpeningArrears']);
        $this->assertFatal($this->workbook([1 => [...$this->headers(1), '<c r="C1" t="e"/>']]), 'xlsx');
    }

    public function test_xlsx_dates_are_iso_and_custom_numeric_formats_remain_numbers(): void
    {
        $file = $this->workbook([
            1 => $this->headers(1, ['CustomerID', 'Name', 'ConnectionDate', 'DisconnectedDate', 'ReconnectedDate', 'OpeningArrears']),
            2 => [$this->text('A2', '0001'), $this->text('B2', 'Synthetic'), $this->number('C2', '46023', 1), $this->number('D2', '46023.5', 2), '<c r="E2" t="d"><v>2026-02-03T04:05:06Z</v></c>', $this->number('F2', '1234567890123456789.00100', 4)],
        ]);
        $row = $this->read($file, 'xlsx')['rows'][0];
        self::assertSame('2026-01-01', $row['values']['ConnectionDate']);
        self::assertSame('2026-01-01T12:00:00', $row['values']['DisconnectedDate']);
        self::assertSame('2026-02-03T04:05:06Z', $row['values']['ReconnectedDate']);
        self::assertSame('date', $row['types']['ConnectionDate']);
        self::assertSame('date', $row['types']['DisconnectedDate']);
        self::assertSame('date', $row['types']['ReconnectedDate']);
        self::assertSame('1234567890123456789.00100', $row['values']['OpeningArrears']);
        self::assertSame('number', $row['types']['OpeningArrears']);
    }

    public function test_scientific_xml_tokens_stay_raw_numbers_even_with_date_display_styles(): void
    {
        $file = $this->workbook([
            1 => $this->headers(1, ['CustomerID', 'Name', 'OpeningArrears', 'ConnectionDate']),
            2 => [$this->number('A2', '1.234567890123456789E+30', 1), $this->text('B2', 'Synthetic'), $this->number('C2', '4.6023e4', 1), $this->number('D2', '4.6023E+0004', 1)],
        ]);
        $row = $this->read($file, 'xlsx')['rows'][0];
        self::assertSame('1.234567890123456789E+30', $row['values']['CustomerID']);
        self::assertSame('4.6023e4', $row['values']['OpeningArrears']);
        self::assertSame('4.6023E+0004', $row['values']['ConnectionDate']);
        self::assertSame('number', $row['types']['CustomerID']);
        self::assertSame('number', $row['types']['OpeningArrears']);
        self::assertSame('number', $row['types']['ConnectionDate']);
    }

    public function test_mixed_number_format_sections_do_not_reinterpret_raw_ids_or_money_as_dates(): void
    {
        $styles = '<styleSheet xmlns="'.$this->mainNamespace().'"><numFmts count="2"><numFmt numFmtId="164" formatCode="[&gt;=50000]0.00;yyyy-mm-dd"/><numFmt numFmtId="165" formatCode="0.00;yyyy-mm-dd"/></numFmts><cellXfs count="3"><xf numFmtId="0"/><xf numFmtId="164"/><xf numFmtId="165"/></cellXfs></styleSheet>';
        $file = $this->workbook([
            1 => $this->headers(1, ['CustomerID', 'Name', 'ConnectionDate', 'OpeningArrears']),
            2 => [$this->number('A2', '900719925474099312345678901', 1), $this->text('B2', 'Synthetic'), $this->number('C2', '46023', 1), $this->number('D2', '123456789012345678901.0000100', 1)],
            3 => [$this->text('A3', '0002'), $this->text('B3', 'Synthetic'), $this->number('C3', '46023', 2), $this->number('D3', '123.456700', 2)],
        ], ['xl/styles.xml' => $styles]);
        $rows = $this->read($file, 'xlsx')['rows'];
        self::assertSame('number', $rows[0]['types']['CustomerID']);
        self::assertSame('900719925474099312345678901', $rows[0]['values']['CustomerID']);
        self::assertSame('number', $rows[0]['types']['OpeningArrears']);
        self::assertSame('123456789012345678901.0000100', $rows[0]['values']['OpeningArrears']);
        self::assertSame('date', $rows[0]['types']['ConnectionDate']);
        self::assertSame('2026-01-01', $rows[0]['values']['ConnectionDate']);
        self::assertSame('number', $rows[1]['types']['ConnectionDate']);
        self::assertSame('46023', $rows[1]['values']['ConnectionDate']);
        self::assertSame('number', $rows[1]['types']['OpeningArrears']);
        self::assertSame('123.456700', $rows[1]['values']['OpeningArrears']);
    }

    public static function customNumberFormats(): array
    {
        return [
            ['0.00 "days; hours"', '46023.123400', 'number', '46023.123400'],
            ['0.00\\; "days"', '123.000100', 'number', '123.000100'],
            ['0.00;0.00;0.00;yyyy-mm-dd', '46023', 'number', '46023'],
            ['yyyy-mm-dd;0.00;0.00', '46023', 'date', '2026-01-01'],
            ['0.00;yyyy-mm-dd;0.00', '-2', 'error', '-2'],
            ['yyyy-mm-dd;0.00;0.00', '-2', 'number', '-2'],
            ['0.00;0.00;yyyy-mm-dd', '-0.000', 'date', '1899-12-31'],
            ['[h]:mm:ss', '1.5', 'number', '1.5'],
            ['yyyy-mm-dd', '4.6023E+0004', 'number', '4.6023E+0004'],
            ['[>50000]0.00;[<=50000]yyyy-mm-dd', '46023', 'date', '2026-01-01'],
            ['[>50000]0.00;[<0]yyyy-mm-dd;0.00000', '46023.000100', 'number', '46023.000100'],
            ['[>9007199254740993.0000000000000000001]yyyy-mm-dd;0.00', '9007199254740993.0000000000000000000', 'number', '9007199254740993.0000000000000000000'],
            ['[>9007199254740993.0000000000000000001]yyyy-mm-dd;0.00', '9007199254740993.0000000000000000002', 'error', '9007199254740993.0000000000000000002'],
        ];
    }

    #[DataProvider('customNumberFormats')]
    public function test_date_format_sections_are_selected_without_float_coercion(string $format, string $raw, string $expectedType, string $expectedValue): void
    {
        $format = htmlspecialchars($format, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $styles = '<styleSheet xmlns="'.$this->mainNamespace().'"><numFmts count="1"><numFmt numFmtId="164" formatCode="'.$format.'"/></numFmts><cellXfs count="2"><xf numFmtId="0"/><xf numFmtId="164"/></cellXfs></styleSheet>';
        $file = $this->workbook([
            1 => $this->headers(1, ['CustomerID', 'Name', 'ConnectionDate']),
            2 => [$this->text('A2', '00001'), $this->text('B2', 'Synthetic'), $this->number('C2', $raw, 1)],
        ], ['xl/styles.xml' => $styles]);
        $row = $this->read($file, 'xlsx')['rows'][0];
        self::assertSame($expectedType, $row['types']['ConnectionDate']);
        self::assertSame($expectedValue, $row['values']['ConnectionDate']);
    }

    public function test_foreign_shared_string_elements_cannot_supply_operational_values(): void
    {
        $strings = '<sst xmlns="'.$this->mainNamespace().'" xmlns:alien="urn:synthetic"><alien:si><alien:t>00001</alien:t></alien:si></sst>';
        $this->assertFatal($this->workbook([
            1 => $this->headers(1),
            2 => ['<c r="A2" t="s"><v>0</v></c>', $this->text('B2', 'Synthetic')],
        ], ['xl/sharedStrings.xml' => $strings]), 'xlsx');
    }

    public function test_openspout_written_native_date_is_read_as_iso(): void
    {
        $file = CustomerImportFixture::xlsx([['0001', 'Synthetic', new \DateTimeImmutable('2026-01-02T00:00:00Z')]], ['CustomerID', 'Name', 'ConnectionDate']);
        $row = $this->read($file, 'xlsx')['rows'][0];
        self::assertSame('2026-01-02', $row['values']['ConnectionDate']);
        self::assertSame('date', $row['types']['ConnectionDate']);
    }

    public function test_invalid_date_cells_are_flagged_without_inventing_dates(): void
    {
        $file = $this->workbook([
            1 => $this->headers(1, ['CustomerID', 'Name', 'ConnectionDate']),
            2 => [$this->text('A2', '1'), $this->text('B2', 'Synthetic'), '<c r="C2" t="d"><v>2026-99-99</v></c>'],
            3 => [$this->text('A3', '2'), $this->text('B3', 'Synthetic'), '<c r="C3" t="d"><v>2026-02-30</v></c>'],
            4 => [$this->text('A4', '3'), $this->text('B4', 'Synthetic'), $this->number('C4', '-1', 1)],
            5 => [$this->text('A5', '4'), $this->text('B5', 'Synthetic'), $this->number('C5', '999999999999999999999', 1)],
        ]);
        $rows = $this->read($file, 'xlsx')['rows'];
        self::assertSame(['error', 'error', 'error', 'error'], array_column(array_column($rows, 'types'), 'ConnectionDate'));
        self::assertSame(['2026-99-99', '2026-02-30', '-1', '999999999999999999999'], array_column(array_column($rows, 'values'), 'ConnectionDate'));
    }

    public function test_inline_rich_text_preserves_text_without_phonetic_annotations(): void
    {
        $file = $this->workbook([
            1 => $this->headers(1),
            2 => [$this->text('A2', '0001'), '<c r="B2" t="inlineStr"><is><r><t>Synthetic </t></r><r><t>&amp; Example</t></r><rPh sb="0" eb="1"><t>phonetic only</t></rPh></is></c>'],
        ]);
        self::assertSame('Synthetic & Example', $this->read($file, 'xlsx')['rows'][0]['values']['Name']);
    }

    public function test_excel_calendars_and_fictitious_leap_day_are_not_invented(): void
    {
        $file = $this->workbook([
            1 => $this->headers(1, ['CustomerID', 'Name', 'ConnectionDate']),
            2 => [$this->text('A2', '1'), $this->text('B2', 'Synthetic'), $this->number('C2', '59', 1)],
            3 => [$this->text('A3', '2'), $this->text('B3', 'Synthetic'), $this->number('C3', '60', 1)],
            4 => [$this->text('A4', '3'), $this->text('B4', 'Synthetic'), $this->number('C4', '61', 1)],
        ]);
        $rows = $this->read($file, 'xlsx')['rows'];
        self::assertSame('1900-02-28', $rows[0]['values']['ConnectionDate']);
        self::assertSame('error', $rows[1]['types']['ConnectionDate']);
        self::assertSame('60', $rows[1]['values']['ConnectionDate']);
        self::assertSame('1900-03-01', $rows[2]['values']['ConnectionDate']);

        $file = $this->workbook([1 => $this->headers(1, ['CustomerID', 'Name', 'ConnectionDate']), 2 => [$this->text('A2', '1'), $this->text('B2', 'Synthetic'), $this->number('C2', '1', 1)]], dates1904: true);
        self::assertSame('1904-01-02', $this->read($file, 'xlsx')['rows'][0]['values']['ConnectionDate']);
    }

    public function test_shared_strings_rich_text_and_escaped_literal_are_preserved(): void
    {
        $strings = '<sst xmlns="'.$this->mainNamespace().'"><si><t>CustomerID</t></si><si><t>Name</t></si><si><t>00009</t></si><si><r><t>Synthetic </t></r><r><t>&amp; Example</t></r><rPh sb="0" eb="1"><t>ignored phonetic</t></rPh></si><si><t>_x005F_x0000_</t></si></sst>';
        $file = $this->workbook([
            1 => ['<c r="A1" t="s"><v>0</v></c>', '<c r="B1" t="s"><v>1</v></c>'],
            2 => ['<c r="A2" t="s"><v>2</v></c>', '<c r="B2" t="s"><v>3</v></c>'],
            3 => ['<c r="A3" t="s"><v>4</v></c>', $this->text('B3', 'Synthetic')],
        ], ['xl/sharedStrings.xml' => $strings]);
        $rows = $this->read($file, 'xlsx')['rows'];
        self::assertSame('00009', $rows[0]['values']['CustomerID']);
        self::assertSame('Synthetic & Example', $rows[0]['values']['Name']);
        self::assertSame('_x0000_', $rows[1]['values']['CustomerID']);
    }

    public static function invalidHeaders(): array
    {
        $cases = [
            ['Name'], ['CustomerID'], ['CustomerID', 'Name', 'Unexpected'],
            ['CustomerID', 'Name', 'Name'], ['CustomerID', 'Name', 'FormLabel', 'FormLabel'],
            ['CustomerID', '', 'Name'], ['customerid', 'Name'], ['CustomerID', 'FullName'],
            ['CustomerID', 'Name', 'InstallationDate'],
        ];
        $data = [];
        foreach (['csv', 'xlsx'] as $format) {
            foreach ($cases as $index => $headers) {
                $data[$format.'-'.$index] = [$format, $headers];
            }
        }

        return $data;
    }

    #[DataProvider('invalidHeaders')]
    public function test_unknown_duplicate_and_partial_headers_are_rejected(string $format, array $headers): void
    {
        $this->assertFatal(CustomerImportFixture::{$format}([], $headers), $format);
    }

    #[DataProvider('formats')]
    public function test_partial_row_one_headers_never_fall_back_to_row_three(string $format): void
    {
        $file = $format === 'csv'
            ? $this->upload("CustomerID,Unexpected\n\nCustomerID,Name\n0001,Synthetic\n", 'csv')
            : $this->workbook([1 => $this->headers(1, ['CustomerID', 'Unexpected']), 3 => $this->headers(3), 4 => [$this->text('A4', '1'), $this->text('B4', 'Synthetic')]]);
        $this->assertFatal($file, $format);
    }

    public static function malformedCsv(): array
    {
        return [
            ["CustomerID;Name\n0001;Synthetic\n"],
            ["CustomerID\tName\n0001\tSynthetic\n"],
            ["CustomerID,Name\n0001\n"],
            ["CustomerID,Name\n0001,Synthetic,Extra\n"],
            ["CustomerID,Name\n0001,\"Unclosed\n"],
            ["CustomerID,Name\n0001,Syn\"thetic\n"],
            ["CustomerID,Name\n0001,\"Synthetic\"suffix\n"],
            ["CustomerID,Name\n0001,Synthetic\xFF\n"],
            ["CustomerID,Name\n0001,Synthetic\0\n"],
            ["\xFF\xFEC\0u\0s\0t\0o\0m\0e\0r\0I\0D\0"],
            [''], ["\n\n\n"],
        ];
    }

    #[DataProvider('malformedCsv')]
    public function test_csv_failures_are_safe_upload_validation_errors(string $source): void
    {
        $this->assertFatal($this->upload($source, 'csv'), 'csv');
    }

    public function test_extra_cells_beyond_headers_are_never_silently_discarded(): void
    {
        $this->assertFatal($this->workbook([1 => $this->headers(1), 2 => [$this->text('A2', '1'), $this->text('B2', 'Synthetic'), $this->text('C2', 'Unexpected')]]), 'xlsx');
        $this->assertFatal($this->upload("CustomerID,Name,FormLabel\n0001,Synthetic\n", 'csv'), 'csv');
    }

    public function test_csv_counts_customer_rows_and_physical_scanned_lines_separately(): void
    {
        $this->config->set('customer-imports.max_rows', 1);
        $file = $this->upload("CustomerID,Name,FormLabel\n,,=ROW()\n\n0001,Synthetic,=ROW()\n", 'csv');
        self::assertSame([4], array_column($this->read($file, 'csv')['rows'], 'row_number'));
        $this->assertFatal($this->upload("CustomerID,Name\n1,Synthetic\n2,Second\n", 'csv'), 'csv');
        $this->config->set('customer-imports.max_scanned_rows', 3);
        $this->assertFatal($file, 'csv');
        $this->assertFatal($this->upload("CustomerID,Name\n1,\"Synthetic\n\nName\"\n", 'csv'), 'csv');
    }

    public function test_csv_configured_file_column_and_unicode_character_limits(): void
    {
        $this->config->set('customer-imports.max_columns', 2);
        $this->assertFatal(CustomerImportFixture::csv([], ['CustomerID', 'Name', 'Phone']), 'csv');
        $this->config->set('customer-imports.max_columns', 32);
        $this->config->set('customer-imports.max_cell_chars', 10);
        self::assertCount(1, $this->read(CustomerImportFixture::csv([['1', str_repeat('é', 10)]], ['CustomerID', 'Name']), 'csv')['rows']);
        $this->assertFatal(CustomerImportFixture::csv([['1', str_repeat('é', 11)]], ['CustomerID', 'Name']), 'csv');
        $this->config->set('customer-imports.max_cell_chars', 4096);
        $this->config->set('customer-imports.max_file_kb', 1);
        $this->assertFatal(CustomerImportFixture::csv([['1', str_repeat('x', 1100)]], ['CustomerID', 'Name']), 'csv');
    }

    public function test_default_row_and_cell_limits_are_used_without_import_configuration(): void
    {
        $records = array_fill(0, 5000, ['1', 'Synthetic']);
        self::assertCount(5000, $this->read(CustomerImportFixture::csv($records, ['CustomerID', 'Name']), 'csv')['rows']);
        $records[] = ['2', 'Extra'];
        $this->assertFatal(CustomerImportFixture::csv($records, ['CustomerID', 'Name']), 'csv');
        $this->assertFatal(CustomerImportFixture::csv([['1', str_repeat('x', 4097)]], ['CustomerID', 'Name']), 'csv');
    }

    public function test_xlsx_bounds_actual_rows_and_cells_without_dimension_metadata(): void
    {
        $this->config->set('customer-imports.max_rows', 1);
        $this->assertFatal($this->workbook([1 => $this->headers(1), 2 => [$this->text('A2', '1'), $this->text('B2', 'Synthetic')], 3 => [$this->text('A3', '2'), $this->text('B3', 'Second')]]), 'xlsx');
        $this->config->set('customer-imports.max_rows', 5000);
        $this->assertFatal($this->workbook([1 => $this->headers(1), 10001 => []]), 'xlsx');
        $this->assertFatal($this->workbook([1 => $this->headers(1), 2 => ['<c r="AG2"/>']]), 'xlsx');
        $this->assertFatal($this->workbook([], ['xl/worksheets/sheet1.xml' => $this->worksheet('<row>'.implode('', $this->headers(1)).'</row><row>'.str_repeat('<c/>', 33).'</row>')]), 'xlsx');
        $this->config->set('customer-imports.max_scanned_rows', 2);
        $this->assertFatal($this->workbook([], ['xl/worksheets/sheet1.xml' => $this->worksheet('<row>'.implode('', $this->headers(1)).'</row><row/><row/>')]), 'xlsx');
    }

    public function test_xlsx_empty_stale_dimensions_do_not_replace_actual_cell_scanning(): void
    {
        $sheet = '<worksheet xmlns="'.$this->mainNamespace().'"><dimension ref="A1:A1"/><sheetData><row r="1">'.implode('', $this->headers(1)).'</row><row r="2">'.$this->text('A2', '1').$this->text('B2', 'Synthetic').'</row></sheetData></worksheet>';
        self::assertCount(1, $this->read($this->workbook([], ['xl/worksheets/sheet1.xml' => $sheet]), 'xlsx')['rows']);
        $this->assertFatal($this->workbook([], ['xl/worksheets/sheet1.xml' => str_replace('</sheetData>', '<row r="3"><c r="AG3"/></row></sheetData>', $sheet)]), 'xlsx');
    }

    public function test_memory_budget_checks_projected_allocations_without_allocating_them(): void
    {
        $budget = new ReaderMemoryBudget(memory_get_usage(true) + 40 * 1024 * 1024);
        $budget->assertAvailable(1024);
        $this->expectException(\RuntimeException::class);
        $budget->assertAvailable(16 * 1024 * 1024);
    }

    public function test_memory_budget_stays_bounded_even_when_php_has_no_memory_limit(): void
    {
        $budget = new ReaderMemoryBudget(-1);
        $this->expectException(\RuntimeException::class);
        $budget->assertAvailable(97 * 1024 * 1024);
    }

    #[DataProvider('formats')]
    public function test_memory_pressure_is_a_safe_upload_validation_error(string $format): void
    {
        $file = CustomerImportFixture::{$format}([['1', 'Synthetic']], ['CustomerID', 'Name']);
        $previous = ini_get('memory_limit');
        $limitMiB = (int) ceil(memory_get_usage(true) / 1048576) + 16;
        self::assertNotFalse(ini_set('memory_limit', $limitMiB.'M'));
        try {
            $this->assertFatal($file, $format);
        } finally {
            ini_set('memory_limit', $previous);
        }
    }

    public function test_relationship_metadata_is_bounded_independently_of_zip_entry_count(): void
    {
        $this->config->set('customer-imports.max_zip_entries', 16);
        $relations = [['customers', 'worksheet', 'worksheets/sheet1.xml'], ['styles', 'styles', 'styles.xml']];
        for ($index = 0; $index < 64; $index++) {
            $relations[] = ['synthetic'.$index, 'worksheet', 'worksheets/sheet1.xml'];
        }
        $file = $this->workbook([1 => $this->headers(1)], ['xl/_rels/workbook.xml.rels' => $this->relationships($relations)]);
        $this->assertFatal($file, 'xlsx');
    }

    public function test_zip_entry_uncompressed_file_and_expansion_limits(): void
    {
        $file = $this->workbook([1 => $this->headers(1)]);
        $this->config->set('customer-imports.max_zip_entries', 2);
        $this->assertFatal($file, 'xlsx');
        $this->config->set('customer-imports.max_zip_entries', 512);
        $this->config->set('customer-imports.max_uncompressed_bytes', 100);
        $this->assertFatal($file, 'xlsx');
        $this->config->set('customer-imports.max_uncompressed_bytes', 33554432);
        $this->config->set('customer-imports.max_file_kb', 1);
        $this->assertFatal($file, 'xlsx');
        $this->config->set('customer-imports.max_file_kb', 5120);
        $this->assertFatal($this->workbook([1 => $this->headers(1)], ['synthetic-expansion.txt' => str_repeat('x', 200000)]), 'xlsx');
    }

    public static function unsafeParts(): array
    {
        return [
            ['../escape.xml', '<safe/>'], ['/absolute.xml', '<safe/>'], ['xl\\escape.xml', '<safe/>'],
            ['XL/workbook.xml', '<safe/>'], ['xl/vbaProject.bin', 'synthetic'],
            ['xl/activeX/activeX1.xml', '<safe/>'], ['xl/externalLinks/externalLink1.xml', '<safe/>'],
            ['xl/embeddings/object.bin', 'synthetic'],
            ['unused.xml', '<!DOCTYPE x [<!ENTITY synthetic "EXPANDED">]><x>&synthetic;</x>'],
            ['unused.xml', '<!DOCTYPE x SYSTEM "https://synthetic.invalid/entity"><x/>'],
            ['unused.xml', '<!DOCTYPE x [<!ENTITY synthetic SYSTEM "file:///synthetic-not-a-real-file">]><x>&synthetic;</x>'],
            ['unused.xml', '<x>&undefined;</x>'], ['unused.xml', '<x>'],
            ['unused.xml', str_repeat('<x>', 34).str_repeat('</x>', 34)],
        ];
    }

    #[DataProvider('unsafeParts')]
    public function test_unsafe_zip_and_xml_parts_are_rejected_even_when_not_in_customers(string $part, string $source): void
    {
        $this->assertFatal($this->workbook([1 => $this->headers(1)], [$part => $source]), 'xlsx');
    }

    public function test_external_relationships_macro_content_types_and_missing_customers_are_rejected(): void
    {
        $file = $this->workbook([1 => $this->headers(1)], ['xl/_rels/workbook.xml.rels' => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="external" Type="'.$this->officeNamespace().'/hyperlink" Target="https://synthetic.invalid" TargetMode="External"/></Relationships>']);
        $this->assertFatal($file, 'xlsx');
        $file = $this->workbook([1 => $this->headers(1)], ['[Content_Types].xml' => str_replace('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml', 'application/vnd.ms-excel.sheet.macroEnabled.main+xml', $this->contentTypes())]);
        $this->assertFatal($file, 'xlsx');
        $file = $this->workbook([1 => $this->headers(1)], ['xl/workbook.xml' => '<workbook xmlns="'.$this->mainNamespace().'" xmlns:r="'.$this->officeNamespace().'"><sheets><sheet name="Sheet1" sheetId="1" r:id="customers"/></sheets></workbook>']);
        $this->assertFatal($file, 'xlsx');
    }

    public function test_encrypted_archive_is_rejected_without_attempting_decryption(): void
    {
        $file = $this->workbook([1 => $this->headers(1)]);
        $zip = new ZipArchive;
        self::assertTrue($zip->open($file->getPathname()));
        $zip->setPassword('synthetic-test-password');
        self::assertTrue($zip->setEncryptionName('xl/worksheets/sheet1.xml', ZipArchive::EM_AES_256));
        $zip->close();
        $this->assertFatal($file, 'xlsx');
    }

    public static function malformedCells(): array
    {
        return [
            ['<row r="2"><c r="A3" t="inlineStr"><is><t>1</t></is></c></row>'],
            ['<row r="2"><c r="A2"/><c r="A2"/></row>'],
            ['<row r="3"/><row r="2"/>'],
            ['<row r="2"><c r="A2" t="s"><v>999</v></c></row>'],
            ['<row r="2"><c r="A2"><v>not numeric</v></c></row>'],
            ['<row r="2"><c r="A2" t="unknown"><v>1</v></c></row>'],
            ['<row r="2"><c r="A2" s="999"><v>1</v></c></row>'],
            ['<row r="2"><c r="A2"><v>1</v><v>2</v></c></row>'],
            ['<row r="2"><c r="A2"><v>1<extra>2</extra>3</v></c></row>'],
            ['<row r="2"><c r="A2"><extra><v>123</v></extra></c></row>'],
            ['<row r="2"><c r="A2">123</c></row>'],
            ['<row r="2"><c r="A2"><alien:c xmlns:alien="urn:synthetic"></alien:c><v>123</v></c><c r="B2" t="inlineStr"><is><t>Synthetic</t></is></c></row>'],
            ['<row r="2"><c r="A2"><f>1+1</f><v>'.str_repeat('1', 4097).'</v></c></row>'],
            ['<row r="2"><c r="A2" t="inlineStr"><is><t>'.str_repeat('x', 4097).'</t></is></c></row>'],
        ];
    }

    #[DataProvider('malformedCells')]
    public function test_malformed_or_oversized_actual_cells_fail_safely(string $body): void
    {
        $sheet = $this->worksheet('<row r="1">'.implode('', $this->headers(1)).'</row>'.$body);
        $this->assertFatal($this->workbook([], ['xl/worksheets/sheet1.xml' => $sheet]), 'xlsx');
    }

    public function test_unsupported_corrupt_and_missing_sources_are_safe(): void
    {
        $file = $this->upload('SYNTHETIC_SENSITIVE_VALUE', 'xlsx');
        $this->assertFatal($file, 'xlsx');
        $this->assertFatal($file, 'xls');
        $path = $file->getPathname();
        unlink($path);
        try {
            (new CustomerSourceReader)->read($path, 'csv');
            self::fail('Expected upload validation.');
        } catch (ValidationException $exception) {
            self::assertSame(['upload'], array_keys($exception->errors()));
            self::assertStringNotContainsString($path, $exception->getMessage());
        }
    }

    private function read(UploadedFile $file, string $extension): array
    {
        return (new CustomerSourceReader)->read($file->getPathname(), $extension);
    }

    private function assertFatal(UploadedFile $file, string $extension): void
    {
        try {
            $this->read($file, $extension);
            self::fail('Expected a safe upload validation error.');
        } catch (ValidationException $exception) {
            self::assertSame([
                'upload' => ['The customer file could not be read. Use a valid Customers CSV or XLSX template within the import limits.'],
            ], $exception->errors());
            self::assertStringNotContainsString($file->getPathname(), $exception->getMessage());
            self::assertStringNotContainsString('SYNTHETIC_SENSITIVE_VALUE', $exception->getMessage());
        }
    }

    private function upload(string $source, string $extension): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'customer-reader-unit-');
        self::assertNotFalse($path);
        $this->temporaryPaths[] = $path;
        file_put_contents($path, $source);

        return new UploadedFile($path, 'synthetic.'.$extension, null, null, true);
    }

    /**
     * @param  array<int, list<string>>  $rows
     * @param  array<string, string>  $extraParts
     */
    private function workbook(array $rows, array $extraParts = [], bool $dates1904 = false): UploadedFile
    {
        $body = '';
        foreach ($rows as $number => $cells) {
            $body .= '<row r="'.$number.'">'.implode('', $cells).'</row>';
        }
        $relations = [
            ['customers', 'worksheet', 'worksheets/sheet1.xml'],
            ['styles', 'styles', 'styles.xml'],
        ];
        if (isset($extraParts['xl/sharedStrings.xml'])) {
            $relations[] = ['strings', 'sharedStrings', 'sharedStrings.xml'];
        }
        $parts = array_replace([
            '[Content_Types].xml' => $this->contentTypes(),
            '_rels/.rels' => $this->relationships([['workbook', 'officeDocument', 'xl/workbook.xml']]),
            'xl/workbook.xml' => '<workbook xmlns="'.$this->mainNamespace().'" xmlns:r="'.$this->officeNamespace().'"><workbookPr date1904="'.($dates1904 ? '1' : '0').'"/><sheets><sheet name="Customers" sheetId="1" r:id="customers"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => $this->relationships($relations),
            'xl/styles.xml' => '<styleSheet xmlns="'.$this->mainNamespace().'"><numFmts count="2"><numFmt numFmtId="164" formatCode="yyyy-mm-dd hh:mm:ss"/><numFmt numFmtId="165" formatCode="0.00000 &quot;days&quot;"/></numFmts><cellXfs count="5"><xf numFmtId="0"/><xf numFmtId="14"/><xf numFmtId="164"/><xf numFmtId="22"/><xf numFmtId="165"/></cellXfs></styleSheet>',
            'xl/worksheets/sheet1.xml' => $this->worksheet($body),
        ], $extraParts);
        $file = $this->upload('', 'xlsx');
        $zip = new ZipArchive;
        self::assertTrue($zip->open($file->getPathname(), ZipArchive::CREATE | ZipArchive::OVERWRITE));
        foreach ($parts as $name => $source) {
            self::assertTrue($zip->addFromString($name, $source));
        }
        self::assertTrue($zip->close());
        clearstatcache(true, $file->getPathname());

        return $file;
    }

    /** @param array<int, list<string>> $customerRows */
    private function multiSheetWorkbook(array $customerRows, int $ignoredSheets = 20, int $formattedRows = 1000, bool $wide = false): UploadedFile
    {
        $sheets = '';
        $overrides = '';
        $parts = [];
        $relations = [['customers', 'worksheet', 'worksheets/sheet1.xml'], ['styles', 'styles', 'styles.xml']];
        $body = '';
        for ($number = 1; $number <= $formattedRows; $number++) {
            $body .= '<row r="'.$number.'" s="0" customFormat="1">'.($wide ? str_repeat('<c/>', 33) : '').'</row>';
        }
        if ($wide) {
            $body .= '<row r="50000"><c r="AG50000"/></row>';
        }
        $ignoredXml = $this->worksheet($body);
        for ($index = 1; $index <= $ignoredSheets; $index++) {
            $part = 'worksheets/synthetic'.$index.'.xml';
            $relations[] = ['ignored'.$index, 'worksheet', $part];
            $sheets .= '<sheet name="SyntheticHistory'.$index.'" sheetId="'.$index.'" r:id="ignored'.$index.'"/>';
            $overrides .= '<Override PartName="/xl/'.$part.'" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $parts['xl/'.$part] = $ignoredXml;
        }
        $sheets .= '<sheet name="Customers" sheetId="'.($ignoredSheets + 1).'" r:id="customers"/>';
        $parts['xl/workbook.xml'] = '<workbook xmlns="'.$this->mainNamespace().'" xmlns:r="'.$this->officeNamespace().'"><sheets>'.$sheets.'</sheets></workbook>';
        $parts['xl/_rels/workbook.xml.rels'] = $this->relationships($relations);
        $parts['[Content_Types].xml'] = str_replace('</Types>', $overrides.'</Types>', $this->contentTypes());

        return $this->workbook($customerRows, $parts);
    }

    private function headers(int $row, array $headers = ['CustomerID', 'Name']): array
    {
        $cells = [];
        foreach ($headers as $index => $header) {
            $column = '';
            for ($number = $index + 1; $number > 0; $number = intdiv($number - 1, 26)) {
                $column = chr(65 + ($number - 1) % 26).$column;
            }
            $cells[] = $this->text($column.$row, $header);
        }

        return $cells;
    }

    private function text(string $reference, string $value): string
    {
        return '<c r="'.$reference.'" t="inlineStr"><is><t xml:space="preserve">'.htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</t></is></c>';
    }

    private function number(string $reference, string $value, int $style = 0): string
    {
        return '<c r="'.$reference.'" s="'.$style.'"><v>'.$value.'</v></c>';
    }

    private function worksheet(string $body): string
    {
        return '<worksheet xmlns="'.$this->mainNamespace().'"><sheetData>'.$body.'</sheetData></worksheet>';
    }

    private function contentTypes(): string
    {
        return '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>';
    }

    private function relationships(array $relations): string
    {
        $xml = '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        foreach ($relations as [$id, $type, $target]) {
            $xml .= '<Relationship Id="'.$id.'" Type="'.$this->officeNamespace().'/'.$type.'" Target="'.$target.'"/>';
        }

        return $xml.'</Relationships>';
    }

    private function mainNamespace(): string
    {
        return 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    }

    private function officeNamespace(): string
    {
        return 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    }
}
