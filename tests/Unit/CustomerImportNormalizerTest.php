<?php

namespace Tests\Unit;

use App\Imports\Customers\CustomerImportNormalizer;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CustomerImportNormalizerTest extends TestCase
{
    private const HEADERS = [
        'CustomerID', 'Name', 'MeterNo', 'Phone', 'Zone', 'Address', 'ConnectionDate',
        'OpeningReading', 'OpeningArrears', 'Status', 'DisconnectedDate',
        'DisconnectedReason', 'ReconnectedDate', 'DisconnectedBy', 'DisconnectedNote',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2030-06-15 12:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_identity_only_data_can_be_ready_with_exactly_the_source_headers(): void
    {
        $result = $this->normalize(['Phone' => '0001234567', 'installed_at' => '2020-01-01', 'current_baseline' => '99']);

        self::assertSame(self::HEADERS, array_keys($result['normalized']));
        self::assertSame('SYNTHETIC-001', $result['normalized']['CustomerID']);
        self::assertSame('Synthetic Customer', $result['normalized']['Name']);
        self::assertSame('0001234567', $result['normalized']['Phone']);
        self::assertSame([], $result['issues']);
        self::assertFalse($result['deferred']);

        foreach (array_diff(self::HEADERS, ['CustomerID', 'Name', 'Phone']) as $field) {
            self::assertNull($result['normalized'][$field]);
        }
    }

    public function test_customer_id_and_name_are_required(): void
    {
        $result = (new CustomerImportNormalizer)->normalize([], []);

        $this->assertIssue($result, 'REQUIRED', 'CustomerID');
        $this->assertIssue($result, 'REQUIRED', 'Name');
        self::assertFalse($result['deferred']);
        self::assertSame(array_fill_keys(self::HEADERS, null), $result['normalized']);

        $result = $this->normalize(['CustomerID' => '', 'Name' => '   ']);
        $this->assertIssue($result, 'REQUIRED', 'CustomerID');
        $this->assertIssue($result, 'REQUIRED', 'Name');
        $this->assertIssue($result, 'TEXT_TRIMMED', 'Name', 'warning');
    }

    public function test_empty_optional_cells_do_not_defer_identity_only_data(): void
    {
        $result = $this->normalize(array_fill_keys(array_diff(self::HEADERS, ['CustomerID', 'Name']), ''));

        self::assertFalse($result['deferred']);
        self::assertSame([], $result['issues']);
        self::assertNull($result['normalized']['OpeningReading']);
        self::assertNull($result['normalized']['OpeningArrears']);
    }

    public function test_long_text_identifiers_and_leading_zeroes_are_preserved(): void
    {
        $id = str_repeat('0', 30).str_repeat('7', 20);
        $meter = str_repeat('8', 50);
        $result = $this->normalize(['CustomerID' => $id, 'MeterNo' => $meter, 'Phone' => '0001234567']);

        self::assertSame($id, $result['normalized']['CustomerID']);
        self::assertSame($meter, $result['normalized']['MeterNo']);
        self::assertSame('0001234567', $result['normalized']['Phone']);
        $this->assertNoErrors($result);
    }

    #[DataProvider('numericIdentifiers')]
    public function test_numeric_identifiers_are_converted_from_strings_without_floats(string|int $token, string $expected): void
    {
        foreach (['CustomerID', 'MeterNo'] as $field) {
            $result = $this->normalize([$field => $token], [$field => 'number']);

            self::assertSame($expected, $result['normalized'][$field]);
            $this->assertIssue($result, 'NUMERIC_IDENTIFIER_CONVERTED', $field, 'warning');
            $this->assertNoErrors($result);
        }
    }

    public static function numericIdentifiers(): iterable
    {
        yield 'integer token' => ['12345', '12345'];
        yield 'exact PHP integer' => [12345, '12345'];
        yield 'integer-valued decimal' => ['00123.000', '123'];
        yield 'positive exponent' => ['1.23456789012345E+14', '123456789012345'];
        yield 'negative exponent' => ['1234500e-2', '12345'];
        yield 'leading fractional point' => ['.12e3', '120'];
        yield 'leading exponent zeroes' => ['12e+00000000000002', '1200'];
        yield 'maximum trusted digits' => ['999999999999999', '999999999999999'];
        yield 'zero' => ['0', '0'];
        yield 'negative zero' => ['-0.00', '0'];
        yield 'bounded zero exponent' => ['0e4096', '0'];
    }

    #[DataProvider('invalidNumericIdentifiers')]
    public function test_unsafe_numeric_identifiers_are_rejected(string $token, string $code): void
    {
        foreach (['CustomerID', 'MeterNo'] as $field) {
            $result = $this->normalize([$field => $token], [$field => 'number']);

            self::assertNull($result['normalized'][$field]);
            $this->assertIssue($result, $code, $field);
        }
    }

    public static function invalidNumericIdentifiers(): iterable
    {
        yield 'sixteen digits' => ['1000000000000000', 'NUMERIC_IDENTIFIER_PRECISION'];
        yield 'scientific precision risk' => ['1.000000000000001e15', 'NUMERIC_IDENTIFIER_PRECISION'];
        yield 'large but bounded exponent' => ['1e4096', 'NUMERIC_IDENTIFIER_PRECISION'];
        yield 'negative' => ['-12', 'INVALID_NUMERIC_IDENTIFIER'];
        yield 'fraction' => ['12.01', 'INVALID_NUMERIC_IDENTIFIER'];
        yield 'fraction after expansion' => ['123e-2', 'INVALID_NUMERIC_IDENTIFIER'];
        yield 'very small fraction' => ['1e-4096', 'INVALID_NUMERIC_IDENTIFIER'];
        yield 'exponent beyond bound' => ['1e4097', 'INVALID_NUMERIC_IDENTIFIER'];
        yield 'negative exponent beyond bound' => ['1e-4097', 'INVALID_NUMERIC_IDENTIFIER'];
        yield 'huge exponent' => ['1e'.str_repeat('9', 300), 'INVALID_NUMERIC_IDENTIFIER'];
        yield 'huge negative exponent' => ['1e-'.str_repeat('9', 300), 'INVALID_NUMERIC_IDENTIFIER'];
        yield 'zero still has bounded exponent' => ['0e999999999999999999999', 'INVALID_NUMERIC_IDENTIFIER'];
        yield 'whitespace' => [' 12', 'INVALID_NUMERIC_IDENTIFIER'];
        yield 'nonfinite' => ['INF', 'INVALID_NUMERIC_IDENTIFIER'];
        yield 'NaN' => ['NaN', 'INVALID_NUMERIC_IDENTIFIER'];
        yield 'thousands separator' => ['1,234', 'INVALID_NUMERIC_IDENTIFIER'];
    }

    #[DataProvider('identityWhitespace')]
    public function test_exact_text_identity_whitespace_is_flagged_but_not_removed(string $field, string $value): void
    {
        $result = $this->normalize([$field => $value]);

        self::assertSame($value, $result['normalized'][$field]);
        $this->assertIssue($result, 'IDENTIFIER_WHITESPACE', $field);
        self::assertNotContains('TEXT_TRIMMED', array_column($result['issues'], 'code'));
    }

    public static function identityWhitespace(): iterable
    {
        yield ['CustomerID', ' SYNTHETIC-001'];
        yield ['MeterNo', 'M-SYNTHETIC '];
        yield ['Phone', ' 0001234567 '];
        yield ['CustomerID', "\u{00A0}SYNTHETIC-001\u{2003}"];
        yield ['MeterNo', '   '];
    }

    #[DataProvider('scientificTextIdentifiers')]
    public function test_scientific_notation_in_text_identifiers_is_not_expanded(string $value): void
    {
        foreach (['CustomerID', 'MeterNo'] as $field) {
            $result = $this->normalize([$field => $value], [$field => 'text']);

            self::assertSame($value, $result['normalized'][$field]);
            $this->assertIssue($result, 'SCIENTIFIC_TEXT_IDENTIFIER', $field);
            self::assertNotContains('NUMERIC_IDENTIFIER_CONVERTED', array_column($result['issues'], 'code'));
        }
    }

    public static function scientificTextIdentifiers(): iterable
    {
        yield ['1E10'];
        yield ['1.2345e+12'];
        yield ['.12e-3'];
        yield ['+12E03'];
    }

    public function test_numeric_phones_are_rejected_even_if_the_token_has_ten_digits(): void
    {
        foreach (['1234567890', '0001234567', '1.23456789e9', 1234567890, 0] as $value) {
            $result = $this->normalize(['Phone' => $value], ['Phone' => 'number']);

            self::assertNull($result['normalized']['Phone']);
            $this->assertIssue($result, 'NUMERIC_PHONE', 'Phone');
            self::assertFalse($result['deferred']);
        }
    }

    public function test_non_ten_digit_text_phones_are_warned_without_padding_or_reformatting(): void
    {
        foreach (['12345', '+000-123-4567', '0'] as $value) {
            $result = $this->normalize(['Phone' => $value]);

            self::assertSame($value, $result['normalized']['Phone']);
            $this->assertIssue($result, 'PHONE_FORMAT', 'Phone', 'warning');
            $this->assertNoErrors($result);
            self::assertFalse($result['deferred']);
        }
    }

    public function test_free_text_is_trimmed_visibly_including_unicode_edge_spaces(): void
    {
        foreach (['Name', 'Zone', 'Address', 'DisconnectedReason', 'DisconnectedBy', 'DisconnectedNote'] as $field) {
            $result = $this->normalize([$field => "\u{00A0} Synthetic text \u{2003}"]);

            self::assertSame('Synthetic text', $result['normalized'][$field]);
            $this->assertIssue($result, 'TEXT_TRIMMED', $field, 'warning');
            $this->assertNoErrors($result);
        }
    }

    public function test_text_limits_count_characters_not_utf8_bytes(): void
    {
        $values = [
            'CustomerID' => str_repeat('7', 50),
            'MeterNo' => str_repeat('8', 50),
            'Name' => str_repeat('é', 150),
            'Phone' => str_repeat('0', 30),
            'Zone' => str_repeat('é', 100),
            'Address' => str_repeat('é', 4096),
            'DisconnectedNote' => str_repeat('é', 4096),
        ];
        $result = $this->normalize($values);

        foreach ($values as $field => $value) {
            self::assertSame($value, $result['normalized'][$field]);
        }

        $this->assertNoErrors($result);
    }

    public function test_field_length_limits_are_enforced(): void
    {
        foreach (['CustomerID' => 50, 'MeterNo' => 50, 'Name' => 150, 'Phone' => 30, 'Zone' => 100] as $field => $limit) {
            $result = $this->normalize([$field => str_repeat('7', $limit + 1)]);
            $this->assertIssue($result, 'TEXT_TOO_LONG', $field);
        }
    }

    public function test_all_source_fields_have_a_4096_character_safety_cap(): void
    {
        foreach (self::HEADERS as $field) {
            $result = $this->normalize([$field => str_repeat('X', 4097)]);

            self::assertNull($result['normalized'][$field]);
            $this->assertIssue($result, 'TEXT_TOO_LONG', $field);
        }
    }

    #[DataProvider('prohibitedControls')]
    public function test_control_characters_are_rejected_before_any_trimming(string $field, string $value): void
    {
        $result = $this->normalize([$field => $value]);

        self::assertNull($result['normalized'][$field]);
        $this->assertIssue($result, 'CONTROL_CHARACTER', $field);
    }

    public static function prohibitedControls(): iterable
    {
        yield ['CustomerID', "SYNTHETIC\n"];
        yield ['MeterNo', "M\t1"];
        yield ['Phone', "0001234567\r"];
        yield ['Name', "Synthetic\tName"];
        yield ['Zone', "Zone\0X"];
        yield ['DisconnectedReason', "Synthetic\nreason"];
        yield ['DisconnectedBy', "Synthetic\tactor"];
        yield ['Address', "Synthetic\vaddress"];
        yield ['DisconnectedNote', "Synthetic\x7Fnote"];
        yield ['Name', "Synthetic\u{202E}Name"];
    }

    public function test_address_and_notes_allow_internal_newlines_and_tabs(): void
    {
        foreach (['Address', 'DisconnectedNote'] as $field) {
            $value = "Synthetic line 1\r\nSynthetic line 2\titem";
            $result = $this->normalize([$field => $value]);

            self::assertSame($value, $result['normalized'][$field]);
            $this->assertNoErrors($result);
        }
    }

    public function test_invalid_utf8_is_rejected_safely(): void
    {
        $result = $this->normalize(['Name' => "Synthetic\xC3\x28"]);

        self::assertNull($result['normalized']['Name']);
        $this->assertIssue($result, 'INVALID_TEXT_ENCODING', 'Name');
    }

    public function test_source_zero_address_is_preserved_with_an_unresolved_policy_issue(): void
    {
        foreach ([['0', 'text'], ['0', 'number'], [0, 'number'], [' 0 ', 'text']] as [$value, $type]) {
            $result = $this->normalize(['Address' => $value], ['Address' => $type]);

            self::assertSame('0', $result['normalized']['Address']);
            $this->assertIssue($result, 'ADDRESS_POLICY_UNRESOLVED', 'Address', 'deferred');
            self::assertTrue($result['deferred']);
            $this->assertNoErrors($result);
        }
    }

    public function test_zero_is_not_treated_as_missing_free_text(): void
    {
        $result = $this->normalize(['Name' => '0', 'Zone' => '0', 'DisconnectedNote' => '0']);

        self::assertSame('0', $result['normalized']['Name']);
        self::assertSame('0', $result['normalized']['Zone']);
        self::assertSame('0', $result['normalized']['DisconnectedNote']);
        $this->assertNoErrors($result);
        self::assertTrue($result['deferred']);
    }

    public function test_all_zero_meters_are_deferred_placeholders(): void
    {
        foreach ([['0', 'text'], ['000000', 'text'], ['0e2', 'number'], [0, 'number']] as [$value, $type]) {
            $result = $this->normalize(['MeterNo' => $value], ['MeterNo' => $type]);

            $this->assertIssue($result, 'PLACEHOLDER_METER', 'MeterNo', 'deferred');
            self::assertTrue($result['deferred']);
            $this->assertNoErrors($result);
        }
    }

    #[DataProvider('serviceEvidence')]
    public function test_every_service_or_evidence_field_defers_the_row(string $field, string $value): void
    {
        $result = $this->normalize([$field => $value]);

        self::assertTrue($result['deferred']);
        $this->assertIssue($result, 'UNVERIFIED_SERVICE_DATA', $field, 'deferred');
        $this->assertNoErrors($result);

        if ($field !== 'MeterNo') {
            self::assertNull($result['normalized']['MeterNo']);
            $this->assertIssue($result, 'MISSING_METER', 'MeterNo', 'deferred');
        }
    }

    public static function serviceEvidence(): iterable
    {
        yield ['MeterNo', 'M-SYNTHETIC'];
        yield ['Zone', 'Synthetic Zone'];
        yield ['Address', 'Synthetic Address'];
        yield ['ConnectionDate', '2020-01-01'];
        yield ['OpeningReading', '0'];
        yield ['OpeningArrears', '0'];
        yield ['Status', 'ACTIVE'];
        yield ['DisconnectedDate', '2021-01-01'];
        yield ['DisconnectedReason', 'Synthetic reason'];
        yield ['ReconnectedDate', '2022-01-01'];
        yield ['DisconnectedBy', 'Synthetic actor'];
        yield ['DisconnectedNote', 'Synthetic note'];
    }

    #[DataProvider('statuses')]
    public function test_source_statuses_are_normalized_without_setting_customer_status(string $source, string $expected): void
    {
        $result = $this->normalize(['Status' => $source]);

        self::assertSame($expected, $result['normalized']['Status']);
        self::assertSame(self::HEADERS, array_keys($result['normalized']));
        $this->assertNoErrors($result);
        self::assertTrue($result['deferred']);

        if (trim($source) !== $expected) {
            $this->assertIssue($result, 'STATUS_NORMALIZED', 'Status', 'warning');
        }

        if (trim($source) !== $source) {
            $this->assertIssue($result, 'TEXT_TRIMMED', 'Status', 'warning');
        }
    }

    public static function statuses(): iterable
    {
        yield ['ACTIVE', 'ACTIVE'];
        yield ['disconnected', 'DISCONNECTED'];
        yield ['Pending', 'PENDING'];
        yield [' closed ', 'CLOSED'];
    }

    public function test_unknown_source_status_is_an_error_without_echoing_source_content(): void
    {
        $result = $this->normalize(['Status' => 'SYNTHETIC-UNKNOWN-STATUS']);

        self::assertNull($result['normalized']['Status']);
        $this->assertIssue($result, 'INVALID_STATUS', 'Status');
        self::assertStringNotContainsString('SYNTHETIC-UNKNOWN-STATUS', json_encode($result['issues'], JSON_THROW_ON_ERROR));
    }

    public function test_valid_iso_dates_include_leap_days_and_today_without_inventing_events(): void
    {
        $values = ['ConnectionDate' => '2028-02-29', 'DisconnectedDate' => '2030-06-15', 'ReconnectedDate' => '2030-06-15'];
        $result = $this->normalize($values, ['ConnectionDate' => 'date']);

        foreach ($values as $field => $value) {
            self::assertSame($value, $result['normalized'][$field]);
        }

        self::assertSame(self::HEADERS, array_keys($result['normalized']));
        self::assertNull($result['normalized']['MeterNo']);
        self::assertNull($result['normalized']['OpeningReading']);
        self::assertTrue($result['deferred']);
        $this->assertNoErrors($result);
    }

    #[DataProvider('invalidDates')]
    public function test_dates_are_strict_and_do_not_guess_or_echo_ambiguous_values(string $value, string $type, string $code): void
    {
        foreach (['ConnectionDate', 'DisconnectedDate', 'ReconnectedDate'] as $field) {
            $result = $this->normalize([$field => $value], [$field => $type]);

            self::assertNull($result['normalized'][$field]);
            $this->assertIssue($result, $code, $field);
            self::assertStringNotContainsString($value, json_encode($result['issues'], JSON_THROW_ON_ERROR));
        }
    }

    public static function invalidDates(): iterable
    {
        yield ['01/02/2020', 'text', 'INVALID_DATE'];
        yield ['02-01-2020', 'text', 'INVALID_DATE'];
        yield ['2020-1-02', 'text', 'INVALID_DATE'];
        yield ['2020-01-2', 'text', 'INVALID_DATE'];
        yield ['2020-01-01T00:00:00Z', 'text', 'INVALID_DATE'];
        yield [' 2020-01-01', 'text', 'INVALID_DATE'];
        yield ['2020-01-01 ', 'text', 'INVALID_DATE'];
        yield ['2027-02-29', 'date', 'INVALID_DATE'];
        yield ['2020-04-31', 'date', 'INVALID_DATE'];
        yield ['2020-13-01', 'text', 'INVALID_DATE'];
        yield ['0000-01-01', 'text', 'INVALID_DATE'];
        yield ['43831', 'number', 'INVALID_DATE'];
        yield ['2020-01-01', 'number', 'INVALID_DATE'];
        yield ['2030-06-16', 'date', 'FUTURE_DATE'];
    }

    public function test_future_date_check_uses_an_explicit_utc_day(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2030-06-15 23:30:00', 'America/Los_Angeles'));
        $result = $this->normalize(['ConnectionDate' => '2030-06-16']);
        $this->assertNoErrors($result);

        $result = $this->normalize(['ConnectionDate' => '2030-06-17']);
        $this->assertIssue($result, 'FUTURE_DATE', 'ConnectionDate');
    }

    #[DataProvider('invalidChronologies')]
    public function test_historical_date_chronology_is_validated(array $dates, string $field): void
    {
        $result = $this->normalize($dates);

        $this->assertIssue($result, 'DATE_CHRONOLOGY', $field);
        self::assertTrue($result['deferred']);
    }

    public static function invalidChronologies(): iterable
    {
        yield [['ConnectionDate' => '2020-02-01', 'DisconnectedDate' => '2020-01-31'], 'DisconnectedDate'];
        yield [['ConnectionDate' => '2020-02-01', 'ReconnectedDate' => '2020-01-31'], 'ReconnectedDate'];
        yield [['DisconnectedDate' => '2020-02-01', 'ReconnectedDate' => '2020-01-31'], 'ReconnectedDate'];
    }

    #[DataProvider('validDecimals')]
    public function test_source_decimals_are_normalized_to_fixed_scales_exactly(string $field, string $value, string $expected): void
    {
        $result = $this->normalize([$field => $value]);

        self::assertSame($expected, $result['normalized'][$field]);
        $this->assertNoErrors($result);
        self::assertTrue($result['deferred']);

        if ($field === 'OpeningReading') {
            $this->assertIssue($result, 'UNVERIFIED_OPENING_READING', $field, 'deferred');
        } else {
            $this->assertIssue($result, 'FINANCIAL_DATA_EXCLUDED', $field, 'warning');
        }
    }

    public static function validDecimals(): iterable
    {
        yield ['OpeningReading', '0', '0.0000'];
        yield ['OpeningReading', '-0.0000', '0.0000'];
        yield ['OpeningReading', '+00012.34', '12.3400'];
        yield ['OpeningReading', '.5', '0.5000'];
        yield ['OpeningReading', '1.', '1.0000'];
        yield ['OpeningReading', '0.0001', '0.0001'];
        yield ['OpeningReading', '99999999.9999', '99999999.9999'];
        yield ['OpeningArrears', '0', '0.00'];
        yield ['OpeningArrears', '-0', '0.00'];
        yield ['OpeningArrears', '+0012.3', '12.30'];
        yield ['OpeningArrears', '-.01', '-0.01'];
        yield ['OpeningArrears', '-9999999999.99', '-9999999999.99'];
        yield ['OpeningArrears', '9999999999.99', '9999999999.99'];
    }

    #[DataProvider('numericDecimals')]
    public function test_raw_numeric_scientific_decimals_are_expanded_losslessly(string $field, string $value, string $expected): void
    {
        $result = $this->normalize([$field => $value], [$field => 'number']);

        self::assertSame($expected, $result['normalized'][$field]);
        $this->assertNoErrors($result);
    }

    public static function numericDecimals(): iterable
    {
        yield ['OpeningReading', '1.2345e2', '123.4500'];
        yield ['OpeningReading', '12345e-4', '1.2345'];
        yield ['OpeningReading', '1e-4', '0.0001'];
        yield ['OpeningReading', '9.99999999999e7', '99999999.9999'];
        yield ['OpeningArrears', '-1.2345E+2', '-123.45'];
        yield ['OpeningArrears', '9.99999999999e9', '9999999999.99'];
        yield ['OpeningArrears', '-1e-2', '-0.01'];
        yield ['OpeningReading', '1.2300000e1', '12.3000'];
        yield ['OpeningReading', '1.2300000', '1.2300'];
        yield ['OpeningArrears', '1.25000000000000E+2', '125.00'];
        yield ['OpeningArrears', '1.2300000', '1.23'];
        yield ['OpeningReading', '0e-4096', '0.0000'];
    }

    #[DataProvider('invalidDecimals')]
    public function test_decimals_reject_precision_range_and_text_exponents_instead_of_rounding(string $field, string $value, string $type, string $code): void
    {
        $result = $this->normalize([$field => $value], [$field => $type]);

        self::assertNull($result['normalized'][$field]);
        $this->assertIssue($result, $code, $field);
        self::assertTrue($result['deferred']);
    }

    public static function invalidDecimals(): iterable
    {
        yield ['OpeningReading', '-0.0001', 'text', 'NEGATIVE_OPENING_READING'];
        yield ['OpeningReading', '100000000', 'text', 'DECIMAL_RANGE'];
        yield ['OpeningReading', '1e8', 'number', 'DECIMAL_RANGE'];
        yield ['OpeningReading', '1.23456', 'text', 'DECIMAL_PRECISION'];
        yield ['OpeningReading', '1.00000', 'text', 'DECIMAL_PRECISION'];
        yield ['OpeningReading', '1e-5', 'number', 'DECIMAL_PRECISION'];
        yield ['OpeningReading', '1.2300001', 'number', 'DECIMAL_PRECISION'];
        yield ['OpeningArrears', '10000000000', 'text', 'DECIMAL_RANGE'];
        yield ['OpeningArrears', '-10000000000', 'text', 'DECIMAL_RANGE'];
        yield ['OpeningArrears', '0.005', 'text', 'DECIMAL_PRECISION'];
        yield ['OpeningArrears', '-0.005', 'text', 'DECIMAL_PRECISION'];
        yield ['OpeningArrears', '1.000', 'text', 'DECIMAL_PRECISION'];
        yield ['OpeningArrears', '1e-3', 'number', 'DECIMAL_PRECISION'];
        yield ['OpeningArrears', '1.000000000000001E+2', 'number', 'DECIMAL_PRECISION'];
        yield ['OpeningReading', '1e2', 'text', 'INVALID_DECIMAL'];
        yield ['OpeningArrears', '1E+2', 'text', 'INVALID_DECIMAL'];
        yield ['OpeningArrears', ' 1.00', 'text', 'INVALID_DECIMAL'];
        yield ['OpeningReading', '1,000', 'text', 'INVALID_DECIMAL'];
        yield ['OpeningReading', 'NaN', 'number', 'INVALID_DECIMAL'];
        yield ['OpeningArrears', 'INF', 'number', 'INVALID_DECIMAL'];
        yield ['OpeningReading', '.', 'text', 'INVALID_DECIMAL'];
        yield ['OpeningArrears', '--1', 'text', 'INVALID_DECIMAL'];
        yield ['OpeningReading', '1e4097', 'number', 'INVALID_DECIMAL'];
        yield ['OpeningArrears', '1e-'.str_repeat('9', 300), 'number', 'INVALID_DECIMAL'];
        yield ['OpeningReading', '2020-01-01', 'date', 'INVALID_DECIMAL'];
    }

    public function test_historical_opening_readings_always_remain_unverified_even_if_invalid(): void
    {
        foreach ([['0', 'text'], [0, 'number'], ['invalid', 'text'], ['0', 'formula'], [null, 'error']] as [$value, $type]) {
            $result = $this->normalize(['OpeningReading' => $value], ['OpeningReading' => $type]);

            $this->assertIssue($result, 'UNVERIFIED_OPENING_READING', 'OpeningReading', 'deferred');
            self::assertTrue($result['deferred']);
            self::assertSame(self::HEADERS, array_keys($result['normalized']));
        }
    }

    public function test_opening_arrears_are_excluded_from_financial_writes_even_when_invalid(): void
    {
        foreach (['0', '-12.34', 'invalid'] as $value) {
            $result = $this->normalize(['OpeningArrears' => $value]);

            $this->assertIssue($result, 'FINANCIAL_DATA_EXCLUDED', 'OpeningArrears', 'warning');
            self::assertTrue($result['deferred']);
            self::assertSame(self::HEADERS, array_keys($result['normalized']));
        }
    }

    public function test_formula_and_error_cells_are_rejected_including_empty_cached_results(): void
    {
        foreach (self::HEADERS as $field) {
            foreach (['formula' => 'FORMULA_NOT_ALLOWED', 'error' => 'SOURCE_CELL_ERROR'] as $type => $code) {
                foreach (['SYNTHETIC-CACHED-VALUE', '', null] as $value) {
                    $result = $this->normalize([$field => $value], [$field => $type]);

                    self::assertNull($result['normalized'][$field]);
                    $this->assertIssue($result, $code, $field);
                    self::assertStringNotContainsString('SYNTHETIC-CACHED-VALUE', json_encode($result['issues'], JSON_THROW_ON_ERROR));

                    if (! in_array($field, ['CustomerID', 'Name', 'Phone'], true)) {
                        self::assertTrue($result['deferred']);
                    }
                }
            }
        }
    }

    public function test_floats_and_other_non_string_values_are_never_coerced(): void
    {
        foreach ([12.0, 1.234567890123456e15, true, [], new \stdClass] as $value) {
            $result = $this->normalize(['CustomerID' => $value], ['CustomerID' => 'number']);

            self::assertNull($result['normalized']['CustomerID']);
            $this->assertIssue($result, 'INVALID_CELL_VALUE', 'CustomerID');
        }

        $result = $this->normalize(['CustomerID' => 123], ['CustomerID' => 'text']);
        $this->assertIssue($result, 'INVALID_CELL_VALUE', 'CustomerID');
    }

    public function test_unsupported_types_and_date_typed_identity_are_rejected(): void
    {
        foreach (['unsupported', [], 123] as $type) {
            $result = $this->normalize(['Phone' => '0001234567'], ['Phone' => $type]);
            $this->assertIssue($result, 'INVALID_CELL_TYPE', 'Phone');
        }

        foreach (['CustomerID', 'MeterNo', 'Phone', 'Name'] as $field) {
            $result = $this->normalize([$field => '2020-01-01'], [$field => 'date']);
            $this->assertIssue($result, 'INVALID_CELL_TYPE', $field);
        }
    }

    public function test_issue_messages_never_echo_rejected_source_values(): void
    {
        $marker = 'SYNTHETIC-CELL-DO-NOT-ECHO';
        $values = array_fill_keys(self::HEADERS, $marker);
        $values['CustomerID'] = ' '.$marker;
        $values['Phone'] = ' '.$marker;
        $result = $this->normalize($values);

        foreach ($result['issues'] as $issue) {
            self::assertSame(['code', 'field', 'message', 'severity'], array_keys($issue));
            self::assertContains($issue['field'], self::HEADERS);
            self::assertContains($issue['severity'], ['error', 'warning', 'deferred']);
            self::assertNotSame('', $issue['code']);
            self::assertStringNotContainsString($marker, $issue['message']);
        }
    }

    public function test_normalization_does_not_mutate_inputs_or_retain_state_between_rows(): void
    {
        $normalizer = new CustomerImportNormalizer;
        $values = ['CustomerID' => 'SYNTHETIC-001', 'Name' => ' Synthetic Customer ', 'OpeningReading' => '0'];
        $types = ['OpeningReading' => 'number'];
        $originalValues = $values;
        $originalTypes = $types;
        $first = $normalizer->normalize($values, $types);

        self::assertSame($originalValues, $values);
        self::assertSame($originalTypes, $types);
        self::assertTrue($first['deferred']);
        self::assertSame($first, $normalizer->normalize($values, $types));

        $second = $normalizer->normalize(['CustomerID' => 'SYNTHETIC-002', 'Name' => 'Synthetic Second'], []);
        self::assertSame([], $second['issues']);
        self::assertFalse($second['deferred']);
        self::assertNull($second['normalized']['OpeningReading']);
    }

    private function normalize(array $values = [], array $types = []): array
    {
        return (new CustomerImportNormalizer)->normalize(array_replace([
            'CustomerID' => 'SYNTHETIC-001',
            'Name' => 'Synthetic Customer',
        ], $values), $types);
    }

    private function assertIssue(array $result, string $code, string $field, string $severity = 'error'): void
    {
        $matches = array_filter($result['issues'], static fn (array $issue): bool => $issue['code'] === $code
            && $issue['field'] === $field && $issue['severity'] === $severity);

        self::assertNotEmpty($matches, 'Expected '.$severity.' issue '.$code.' for '.$field.'.');
    }

    private function assertNoErrors(array $result): void
    {
        self::assertSame([], array_values(array_filter($result['issues'], static fn (array $issue): bool => $issue['severity'] === 'error')));
    }
}
