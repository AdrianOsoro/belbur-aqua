<?php

namespace Tests\Unit;

use App\Imports\Customers\CustomerIdentityReadiness;
use App\Imports\Customers\CustomerImportNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CustomerIdentityReadinessTest extends TestCase
{
    public function test_policy_constants_and_empty_result_match_the_public_contract(): void
    {
        self::assertSame('customer-identity-v1', CustomerIdentityReadiness::POLICY_VERSION);
        self::assertSame('belbur-google-customers', CustomerIdentityReadiness::SOURCE_SYSTEM);
        self::assertSame(['READY', 'REVIEW_REQUIRED', 'BLOCKED'], CustomerIdentityReadiness::STATES);

        foreach ([false, true] as $checked) {
            self::assertSame([
                'rows' => [],
                'summary' => ['total' => 0, 'ready' => 0, 'review_required' => 0, 'blocked' => 0, 'source_ready' => 0],
                'database_checked' => $checked,
            ], $this->classifier()->assess([], databaseChecked: $checked));
        }
    }

    public function test_valid_identity_is_ready_only_after_target_checks_and_has_the_exact_row_shape(): void
    {
        $identity = ['CustomerID' => 'SYNTHETIC-001', 'Name' => 'Synthetic Customer', 'Phone' => '0001234567'];
        $fingerprint = hash('sha256', json_encode([
            CustomerIdentityReadiness::POLICY_VERSION, CustomerIdentityReadiness::SOURCE_SYSTEM, $identity,
        ], JSON_THROW_ON_ERROR));

        self::assertSame([
            'rows' => [[
                'source_row' => 91,
                'identity_readiness' => 'READY',
                'identity_fingerprint' => $fingerprint,
                'identity' => $identity,
                'issues' => [],
                'binding_state' => 'UNBOUND',
                'customer_id' => null,
            ]],
            'summary' => ['total' => 1, 'ready' => 1, 'review_required' => 0, 'blocked' => 0, 'source_ready' => 1],
            'database_checked' => true,
        ], $this->classifier()->assess([$this->source(rowNumber: 91)], databaseChecked: true));
    }

    #[DataProvider('serviceEvidence')]
    public function test_service_and_balance_changes_do_not_affect_identity_or_its_fingerprint(array $values, array $types): void
    {
        $classifier = $this->classifier();
        $baseline = $classifier->assess([$this->source()], databaseChecked: true);
        $source = $this->source($values, $types, rowNumber: 700);
        $source['filename'] = 'a-different-synthetic-file.xlsx';
        $source['issues'] = [['code' => 'DUPLICATE_METER', 'field' => 'MeterNo', 'message' => 'Phase 1 conflict.', 'severity' => 'error']];
        $source['category'] = 'CONFLICT';
        $row = $classifier->assess([$source], databaseChecked: true)['rows'][0];

        self::assertSame(700, $row['source_row']);
        self::assertSame('READY', $row['identity_readiness']);
        self::assertSame($baseline['rows'][0]['identity'], $row['identity']);
        self::assertSame($baseline['rows'][0]['identity_fingerprint'], $row['identity_fingerprint']);
        self::assertSame([], $row['issues']);
    }

    public static function serviceEvidence(): iterable
    {
        yield 'meter and service location' => [['MeterNo' => '0000', 'Zone' => 'Synthetic Zone', 'Address' => '0'], []];
        yield 'valid historical balances' => [['OpeningReading' => '123.4567', 'OpeningArrears' => '-99.99'], []];
        yield 'invalid reading and balance' => [['OpeningReading' => '-1', 'OpeningArrears' => 'not a decimal'], []];
        yield 'raw numeric balances' => [['OpeningReading' => '1e3', 'OpeningArrears' => '9.99e2'], ['OpeningReading' => 'number', 'OpeningArrears' => 'number']];
        yield 'invalid dates and status' => [['ConnectionDate' => 'ambiguous', 'DisconnectedDate' => '9999-01-01', 'Status' => 'not a status'], []];
        yield 'historical service data' => [[
            'Status' => 'CLOSED', 'DisconnectedDate' => '2020-01-01', 'ReconnectedDate' => '2020-02-01',
            'DisconnectedReason' => 'Synthetic reason', 'DisconnectedBy' => 'Synthetic actor', 'DisconnectedNote' => 'Synthetic note',
        ], []];
        yield 'service formulas and source errors' => [['MeterNo' => 'cached value', 'OpeningArrears' => null], ['MeterNo' => 'formula', 'OpeningArrears' => 'error']];
        yield 'empty service cells with invalid types' => [[], ['OpeningReading' => 'unsupported', 'OpeningArrears' => 'formula']];
        yield 'unrelated operational-looking columns' => [['balance' => '100', 'status' => 'ACTIVE', 'installed_at' => '2020-01-01'], []];
    }

    public function test_identity_projection_leaves_full_normalizer_classification_untouched(): void
    {
        $normalizer = new CustomerImportNormalizer;
        $source = $this->source(['MeterNo' => '0000', 'OpeningReading' => '-1', 'OpeningArrears' => 'invalid', 'Status' => 'unknown']);
        $phaseOne = $normalizer->normalize($source['values'], $source['types']);
        self::assertTrue($phaseOne['deferred']);
        self::assertContains('NEGATIVE_OPENING_READING', array_column($phaseOne['issues'], 'code'));
        self::assertContains('FINANCIAL_DATA_EXCLUDED', array_column($phaseOne['issues'], 'code'));

        $result = (new CustomerIdentityReadiness($normalizer))->assess([$source], databaseChecked: true);

        self::assertSame('READY', $result['rows'][0]['identity_readiness']);
        self::assertSame([], $result['rows'][0]['issues']);
        self::assertSame($phaseOne, $normalizer->normalize($source['values'], $source['types']));
    }

    #[DataProvider('identityChanges')]
    public function test_each_exact_canonical_identity_change_changes_the_fingerprint(array $change): void
    {
        $classifier = $this->classifier();
        $before = $classifier->assess([$this->source()], databaseChecked: true)['rows'][0];
        $after = $classifier->assess([$this->source($change)], databaseChecked: true)['rows'][0];

        self::assertSame('READY', $after['identity_readiness']);
        self::assertNotSame($before['identity_fingerprint'], $after['identity_fingerprint']);
    }

    public static function identityChanges(): iterable
    {
        yield 'customer ID' => [['CustomerID' => 'SYNTHETIC-002']];
        yield 'customer name' => [['Name' => 'Another Synthetic Customer']];
        yield 'name case is part of exact identity' => [['Name' => 'synthetic customer']];
        yield 'phone' => [['Phone' => '0007654321']];
        yield 'missing optional phone' => [['Phone' => null]];
    }

    public function test_fingerprint_uses_canonical_values_instead_of_raw_formatting_or_row_position(): void
    {
        $classifier = $this->classifier();
        $baseline = $classifier->assess([$this->source(['CustomerID' => '7', 'Phone' => null])], databaseChecked: true)['rows'][0];
        $normalized = $classifier->assess([
            $this->source(['CustomerID' => '7.000e0', 'Name' => "\u{00A0} Synthetic Customer \u{2003}", 'Phone' => ''], ['CustomerID' => 'number'], 88),
        ], databaseChecked: true)['rows'][0];

        self::assertSame($baseline['identity'], $normalized['identity']);
        self::assertSame($baseline['identity_fingerprint'], $normalized['identity_fingerprint']);
        self::assertSame('READY', $normalized['identity_readiness']);
        $this->assertIssue($normalized, 'NUMERIC_IDENTIFIER_CONVERTED', 'CustomerID', 'warning');
        $this->assertIssue($normalized, 'TEXT_TRIMMED', 'Name', 'warning');
    }

    #[DataProvider('losslessNumericIds')]
    public function test_thirteen_digit_raw_numeric_ids_and_nine_digit_text_phones_are_warning_only(string $token): void
    {
        $classifier = $this->classifier();
        $result = $classifier->assess([
            $this->source(['CustomerID' => $token, 'Phone' => '612345678'], ['CustomerID' => 'number']),
        ], databaseChecked: true);
        $row = $result['rows'][0];
        $text = $classifier->assess([$this->source(['CustomerID' => '1234567890123', 'Phone' => '612345678'])], databaseChecked: true)['rows'][0];

        self::assertSame('1234567890123', $row['identity']['CustomerID']);
        self::assertSame('612345678', $row['identity']['Phone']);
        self::assertSame('READY', $row['identity_readiness']);
        self::assertSame($text['identity_fingerprint'], $row['identity_fingerprint']);
        self::assertSame(1, $result['summary']['source_ready']);
        $this->assertIssue($row, 'NUMERIC_IDENTIFIER_CONVERTED', 'CustomerID', 'warning');
        $this->assertIssue($row, 'PHONE_FORMAT', 'Phone', 'warning');
    }

    public static function losslessNumericIds(): iterable
    {
        yield 'raw XML integer' => ['1234567890123'];
        yield 'raw XML scientific notation' => ['1.234567890123E+12'];
        yield 'raw XML negative exponent' => ['123456789012300e-2'];
    }

    public function test_existing_thirty_character_text_phone_rule_is_not_replaced_with_a_ten_digit_requirement(): void
    {
        $phone = '+'.str_repeat('1', 29);
        $row = $this->classifier()->assess([$this->source(['Phone' => $phone])], databaseChecked: true)['rows'][0];

        self::assertSame('READY', $row['identity_readiness']);
        self::assertSame($phone, $row['identity']['Phone']);
        $this->assertIssue($row, 'PHONE_FORMAT', 'Phone', 'warning');
    }

    #[DataProvider('invalidIdentity')]
    public function test_identity_normalizer_errors_block_and_do_not_count_as_source_ready(array $values, array $types, string $code, string $field): void
    {
        foreach ([false, true] as $checked) {
            $result = $this->classifier()->assess([$this->source($values, $types)], databaseChecked: $checked);
            $row = $result['rows'][0];

            self::assertSame('BLOCKED', $row['identity_readiness']);
            self::assertSame('NOT_CHECKED', $row['binding_state']);
            self::assertNull($row['customer_id']);
            self::assertSame(['total' => 1, 'ready' => 0, 'review_required' => 0, 'blocked' => 1, 'source_ready' => 0], $result['summary']);
            $this->assertIssue($row, $code, $field);
        }
    }

    public static function invalidIdentity(): iterable
    {
        yield 'missing customer ID' => [['CustomerID' => null], [], 'REQUIRED', 'CustomerID'];
        yield 'missing name' => [['Name' => '   '], [], 'REQUIRED', 'Name'];
        yield 'numeric phone' => [['Phone' => '1234567890'], ['Phone' => 'number'], 'NUMERIC_PHONE', 'Phone'];
        yield 'phone longer than thirty characters' => [['Phone' => str_repeat('1', 31)], [], 'TEXT_TOO_LONG', 'Phone'];
        yield 'sixteen digit numeric ID' => [['CustomerID' => '1234567890123456'], ['CustomerID' => 'number'], 'NUMERIC_IDENTIFIER_PRECISION', 'CustomerID'];
        yield 'fractional numeric ID' => [['CustomerID' => '7.1'], ['CustomerID' => 'number'], 'INVALID_NUMERIC_IDENTIFIER', 'CustomerID'];
        yield 'scientific notation stored as text' => [['CustomerID' => '1.234567890123E+12'], [], 'SCIENTIFIC_TEXT_IDENTIFIER', 'CustomerID'];
        yield 'exact ID whitespace' => [['CustomerID' => ' 7'], [], 'IDENTIFIER_WHITESPACE', 'CustomerID'];
        yield 'phone whitespace' => [['Phone' => ' 0001234567'], [], 'IDENTIFIER_WHITESPACE', 'Phone'];
        yield 'oversized name' => [['Name' => str_repeat('é', 151)], [], 'TEXT_TOO_LONG', 'Name'];
        yield 'name control character' => [['Name' => "Synthetic\nCustomer"], [], 'CONTROL_CHARACTER', 'Name'];
        yield 'invalid encoding' => [['Name' => "\xFF"], [], 'INVALID_TEXT_ENCODING', 'Name'];
        yield 'date typed name' => [['Name' => '2020-01-01'], ['Name' => 'date'], 'INVALID_CELL_TYPE', 'Name'];
        yield 'unsupported identity type' => [[], ['Phone' => 'unsupported'], 'INVALID_CELL_TYPE', 'Phone'];
        yield 'binary floating point ID' => [['CustomerID' => 1234567890123.0], ['CustomerID' => 'number'], 'INVALID_CELL_VALUE', 'CustomerID'];
    }

    public function test_formula_and_error_identity_cells_are_never_used_even_with_empty_cached_values(): void
    {
        foreach (['CustomerID', 'Name', 'Phone'] as $field) {
            foreach (['formula' => 'FORMULA_NOT_ALLOWED', 'error' => 'SOURCE_CELL_ERROR'] as $type => $code) {
                foreach (['SYNTHETIC-CACHED-SECRET', '', null] as $cached) {
                    $result = $this->classifier()->assess([$this->source([$field => $cached], [$field => $type])], databaseChecked: true);
                    $row = $result['rows'][0];

                    self::assertSame('BLOCKED', $row['identity_readiness']);
                    self::assertNull($row['identity'][$field]);
                    self::assertSame(0, $result['summary']['source_ready']);
                    $this->assertIssue($row, $code, $field);
                    self::assertStringNotContainsString('SYNTHETIC-CACHED-SECRET', json_encode($row['issues'], JSON_THROW_ON_ERROR));
                }
            }
        }
    }

    public function test_all_canonical_duplicate_ids_are_blocked_but_text_leading_zeroes_are_distinct(): void
    {
        $result = $this->classifier()->assess([
            $this->source(['CustomerID' => '7.0e0'], ['CustomerID' => 'number'], 4),
            $this->source(['CustomerID' => '7'], rowNumber: 8),
            $this->source(['CustomerID' => '7', 'Name' => null], rowNumber: 9),
            $this->source(['CustomerID' => '0007'], rowNumber: 12),
        ], databaseChecked: true);

        self::assertSame(['BLOCKED', 'BLOCKED', 'BLOCKED', 'READY'], array_column($result['rows'], 'identity_readiness'));
        self::assertSame(['7', '7', '7', '0007'], array_column(array_column($result['rows'], 'identity'), 'CustomerID'));
        self::assertSame(['total' => 4, 'ready' => 1, 'review_required' => 0, 'blocked' => 3, 'source_ready' => 1], $result['summary']);
        foreach (array_slice($result['rows'], 0, 3) as $row) {
            $this->assertIssue($row, 'DUPLICATE_CUSTOMER_ID', 'CustomerID');
        }
        self::assertNotContains('DUPLICATE_CUSTOMER_ID', array_column($result['rows'][3]['issues'], 'code'));
    }

    public function test_duplicate_meters_shared_phones_and_even_shared_source_name_phone_pairs_do_not_merge_or_block_distinct_ids(): void
    {
        $result = $this->classifier()->assess([
            $this->source(['CustomerID' => 'SYNTHETIC-001', 'MeterNo' => 'SAME-METER', 'OpeningArrears' => 'invalid'], rowNumber: 4),
            $this->source(['CustomerID' => 'SYNTHETIC-002', 'MeterNo' => 'SAME-METER', 'OpeningArrears' => '99.99'], rowNumber: 5),
        ], databaseChecked: true);

        self::assertSame(['READY', 'READY'], array_column($result['rows'], 'identity_readiness'));
        self::assertSame([null, null], array_column($result['rows'], 'customer_id'));
        self::assertSame([[], []], array_column($result['rows'], 'issues'));
        self::assertSame(['total' => 2, 'ready' => 2, 'review_required' => 0, 'blocked' => 0, 'source_ready' => 2], $result['summary']);
    }

    public function test_valid_source_is_review_required_when_target_database_was_not_checked_even_if_context_was_supplied(): void
    {
        $source = $this->source();
        $result = $this->classifier()->assess([$source], [$this->customer()], [$this->binding($source)]);
        $row = $result['rows'][0];

        self::assertFalse($result['database_checked']);
        self::assertSame('REVIEW_REQUIRED', $row['identity_readiness']);
        self::assertSame('NOT_CHECKED', $row['binding_state']);
        self::assertNull($row['customer_id']);
        self::assertSame(['total' => 1, 'ready' => 0, 'review_required' => 1, 'blocked' => 0, 'source_ready' => 1], $result['summary']);
        $this->assertIssue($row, 'TARGET_DATABASE_NOT_CHECKED', 'CustomerID', 'warning');
        self::assertNotContains('MATCHING_BINDING', array_column($row['issues'], 'code'));
        self::assertNotContains('EXISTING_CUSTOMER_ID', array_column($row['issues'], 'code'));
    }

    public function test_source_duplicates_still_block_without_a_target_database_check(): void
    {
        $result = $this->classifier()->assess([$this->source(rowNumber: 4), $this->source(rowNumber: 5)]);

        self::assertSame(['BLOCKED', 'BLOCKED'], array_column($result['rows'], 'identity_readiness'));
        self::assertSame(0, $result['summary']['source_ready']);
        self::assertSame(0, $result['summary']['review_required']);
    }

    public function test_an_existing_legacy_id_blocks_without_proven_binding_even_when_all_identity_values_match(): void
    {
        $result = $this->classifier()->assess([$this->source()], [$this->customer()], databaseChecked: true);
        $row = $result['rows'][0];

        self::assertSame('BLOCKED', $row['identity_readiness']);
        self::assertSame('UNBOUND', $row['binding_state']);
        self::assertNull($row['customer_id']);
        self::assertSame(1, $result['summary']['source_ready']);
        $this->assertIssue($row, 'EXISTING_CUSTOMER_ID', 'CustomerID');
    }

    public function test_target_legacy_ids_are_exact_strings_not_integer_equivalents(): void
    {
        $row = $this->classifier()->assess([
            $this->source(['CustomerID' => '0007', 'Name' => 'Different Synthetic Name']),
        ], [$this->customer(['legacy_customer_id' => '7'])], databaseChecked: true)['rows'][0];

        self::assertSame('READY', $row['identity_readiness']);
        self::assertNull($row['customer_id']);
    }

    #[DataProvider('possibleMatches')]
    public function test_case_folded_name_and_exact_phone_on_another_id_require_review_without_adoption(string $sourceName, string $targetName, ?string $targetLegacy): void
    {
        $result = $this->classifier()->assess([
            $this->source(['Name' => $sourceName]),
        ], [$this->customer(['name' => $targetName, 'legacy_customer_id' => $targetLegacy])], databaseChecked: true);
        $row = $result['rows'][0];

        self::assertSame('REVIEW_REQUIRED', $row['identity_readiness']);
        self::assertSame('UNBOUND', $row['binding_state']);
        self::assertNull($row['customer_id']);
        self::assertSame(1, $result['summary']['source_ready']);
        $this->assertIssue($row, 'POSSIBLE_CUSTOMER_MATCH', 'CustomerID', 'warning');
    }

    public static function possibleMatches(): iterable
    {
        yield 'different legacy ID' => ['Synthetic Customer', 'SYNTHETIC CUSTOMER', 'SYNTHETIC-OTHER'];
        yield 'target has no legacy ID' => ['Synthetic Customer', 'synthetic customer', null];
        yield 'Unicode case folding' => ['Straße', 'STRASSE', 'SYNTHETIC-OTHER'];
    }

    #[DataProvider('nonMatches')]
    public function test_phone_alone_name_alone_and_missing_phones_never_create_a_target_match(array $sourceValues, array $targetValues): void
    {
        $row = $this->classifier()->assess([
            $this->source($sourceValues),
        ], [$this->customer(array_replace(['legacy_customer_id' => 'SYNTHETIC-OTHER'], $targetValues))], databaseChecked: true)['rows'][0];

        self::assertSame('READY', $row['identity_readiness']);
        self::assertSame([], $row['issues']);
        self::assertNull($row['customer_id']);
    }

    public static function nonMatches(): iterable
    {
        yield 'phone only' => [[], ['name' => 'A Different Synthetic Customer']];
        yield 'name only' => [[], ['phone' => '0007654321']];
        yield 'both phones absent' => [['Phone' => null], ['phone' => null]];
        yield 'target phone absent' => [[], ['phone' => null]];
    }

    public function test_matching_binding_is_review_required_not_ready_to_create_regardless_of_migration_hold_or_status(): void
    {
        $source = $this->source();
        $binding = $this->binding($source);
        $baseline = $this->classifier()->assess([$source], databaseChecked: true)['rows'][0];

        foreach ([[], ['migration_hold' => true, 'status' => 'PENDING'], ['migration_hold' => false, 'status' => 'ACTIVE']] as $state) {
            $customer = $this->customer($state);
            $result = $this->classifier()->assess([$source], [$customer], [$binding], true);
            $row = $result['rows'][0];

            self::assertSame('REVIEW_REQUIRED', $row['identity_readiness']);
            self::assertSame('MATCHING_BINDING', $row['binding_state']);
            self::assertSame(41, $row['customer_id']);
            self::assertSame($baseline['identity_fingerprint'], $row['identity_fingerprint']);
            self::assertSame(['total' => 1, 'ready' => 0, 'review_required' => 1, 'blocked' => 0, 'source_ready' => 1], $result['summary']);
            $this->assertIssue($row, 'MATCHING_BINDING', 'CustomerID', 'warning');
            self::assertNotContains('EXISTING_CUSTOMER_ID', array_column($row['issues'], 'code'));
            self::assertNotContains('POSSIBLE_CUSTOMER_MATCH', array_column($row['issues'], 'code'));
            self::assertSame($this->customer($state), $customer);
        }
    }

    public function test_changed_source_identity_conflicts_with_the_binding_receipt(): void
    {
        $original = $this->source();
        foreach ([['Name' => 'Changed Synthetic Name'], ['Phone' => '0007654321']] as $change) {
            $result = $this->classifier()->assess([$this->source($change)], [$this->customer()], [$this->binding($original)], true);
            $row = $result['rows'][0];

            self::assertSame('BLOCKED', $row['identity_readiness']);
            self::assertSame('BINDING_CONFLICT', $row['binding_state']);
            self::assertNull($row['customer_id']);
            self::assertSame(1, $result['summary']['source_ready']);
            $this->assertIssue($row, 'BINDING_CONFLICT', 'CustomerID');
        }
    }

    #[DataProvider('targetDrift')]
    public function test_target_identity_drift_blocks_instead_of_restoring_the_bound_customer(array $change): void
    {
        $source = $this->source();
        $customer = $this->customer(array_replace(['migration_hold' => false], $change));
        $before = $customer;
        $result = $this->classifier()->assess([$source], [$customer], [$this->binding($source)], true);
        $row = $result['rows'][0];

        self::assertSame('BLOCKED', $row['identity_readiness']);
        self::assertSame('DRIFT_REVIEW', $row['binding_state']);
        self::assertNull($row['customer_id']);
        self::assertSame(1, $result['summary']['source_ready']);
        $this->assertIssue($row, 'DRIFT_REVIEW', 'CustomerID');
        self::assertSame($before, $customer);
    }

    public static function targetDrift(): iterable
    {
        yield 'legacy ID changed' => [['legacy_customer_id' => 'SYNTHETIC-OTHER']];
        yield 'legacy ID removed' => [['legacy_customer_id' => null]];
        yield 'name changed' => [['name' => 'Changed Synthetic Customer']];
        yield 'name case changed' => [['name' => 'SYNTHETIC CUSTOMER']];
        yield 'target name must not be normalized back to the source' => [['name' => ' Synthetic Customer ']];
        yield 'phone changed' => [['phone' => '0007654321']];
        yield 'phone removed' => [['phone' => null]];
    }

    public function test_a_missing_binding_target_blocks_instead_of_becoming_ready_to_recreate(): void
    {
        $source = $this->source();
        $result = $this->classifier()->assess([$source], [], [$this->binding($source)], true);
        $row = $result['rows'][0];

        self::assertSame('BLOCKED', $row['identity_readiness']);
        self::assertSame('BINDING_CONFLICT', $row['binding_state']);
        self::assertNull($row['customer_id']);
        self::assertSame(1, $result['summary']['source_ready']);
        $this->assertIssue($row, 'BINDING_CONFLICT', 'CustomerID');
    }

    public function test_receipts_are_scoped_to_exact_source_system_and_legacy_id(): void
    {
        $source = $this->source();
        foreach ([['source_system' => 'another-source'], ['legacy_customer_id' => 'SYNTHETIC-OTHER']] as $change) {
            $row = $this->classifier()->assess([$source], [$this->customer()], [$this->binding($source, $change)], true)['rows'][0];

            self::assertSame('BLOCKED', $row['identity_readiness']);
            self::assertSame('UNBOUND', $row['binding_state']);
            self::assertNull($row['customer_id']);
            $this->assertIssue($row, 'EXISTING_CUSTOMER_ID', 'CustomerID');
        }

        $row = $this->classifier()->assess([$source], [$this->customer()], [
            $this->binding($source), $this->binding($source, ['source_system' => 'another-source']),
        ], true)['rows'][0];
        self::assertSame('MATCHING_BINDING', $row['binding_state']);
        self::assertSame('REVIEW_REQUIRED', $row['identity_readiness']);
    }

    public function test_multiple_receipts_or_ambiguous_target_snapshots_fail_closed(): void
    {
        $source = $this->source();
        $customer = $this->customer();
        $binding = $this->binding($source);
        foreach ([
            [[$customer], [$binding, $binding]],
            [[$customer], [$binding, array_replace($binding, ['customer_id' => 42])]],
            [[$customer, $customer], [$binding]],
        ] as [$customers, $bindings]) {
            $row = $this->classifier()->assess([$source], $customers, $bindings, true)['rows'][0];

            self::assertSame('BLOCKED', $row['identity_readiness']);
            self::assertSame('BINDING_CONFLICT', $row['binding_state']);
            self::assertNull($row['customer_id']);
            $this->assertIssue($row, 'BINDING_CONFLICT', 'CustomerID');
        }
    }

    public function test_a_consistent_binding_does_not_exempt_another_customer_with_the_same_legacy_id(): void
    {
        $source = $this->source();
        $row = $this->classifier()->assess([$source], [
            $this->customer(), $this->customer(['id' => 42]),
        ], [$this->binding($source)], true)['rows'][0];

        self::assertSame('BLOCKED', $row['identity_readiness']);
        self::assertSame('MATCHING_BINDING', $row['binding_state']);
        self::assertSame(41, $row['customer_id']);
        $this->assertIssue($row, 'EXISTING_CUSTOMER_ID', 'CustomerID');
    }

    public function test_summary_counts_source_validity_before_target_conflicts_and_reviews(): void
    {
        $result = $this->classifier()->assess([
            $this->source(['CustomerID' => 'READY', 'Name' => 'Ready Synthetic Customer'], rowNumber: 4),
            $this->source(['CustomerID' => 'EXISTING', 'Name' => 'Existing Synthetic Customer'], rowNumber: 5),
            $this->source(['CustomerID' => 'POSSIBLE', 'Name' => 'Possible Synthetic Customer'], rowNumber: 6),
            $this->source(['CustomerID' => 'INVALID', 'Name' => null], rowNumber: 7),
        ], [
            $this->customer(['id' => 41, 'legacy_customer_id' => 'EXISTING', 'name' => 'Existing Synthetic Customer']),
            $this->customer(['id' => 42, 'legacy_customer_id' => 'ANOTHER', 'name' => 'POSSIBLE SYNTHETIC CUSTOMER']),
        ], databaseChecked: true);

        self::assertSame(['READY', 'BLOCKED', 'REVIEW_REQUIRED', 'BLOCKED'], array_column($result['rows'], 'identity_readiness'));
        self::assertSame(['total' => 4, 'ready' => 1, 'review_required' => 1, 'blocked' => 2, 'source_ready' => 3], $result['summary']);
        self::assertSame([4, 5, 6, 7], array_column($result['rows'], 'source_row'));
    }

    public function test_assessment_is_repeatable_does_not_mutate_inputs_and_retains_no_duplicate_or_binding_state(): void
    {
        $classifier = $this->classifier();
        $source = $this->source(['OpeningArrears' => 'invalid']);
        $sources = ['synthetic-row' => $source];
        $customers = [$this->customer(['migration_hold' => false])];
        $bindings = [$this->binding($source)];
        $before = [$sources, $customers, $bindings];
        $first = $classifier->assess($sources, $customers, $bindings, true);

        $classifier->assess([$source, $source], $customers, $bindings, true);
        self::assertSame($first, $classifier->assess($sources, $customers, $bindings, true));
        self::assertSame($before, [$sources, $customers, $bindings]);
        self::assertTrue(array_is_list($first['rows']));
        self::assertTrue(array_is_list($first['rows'][0]['issues']));

        $unbound = $classifier->assess([$this->source(['CustomerID' => 'SYNTHETIC-002'])], databaseChecked: true)['rows'][0];
        self::assertSame('READY', $unbound['identity_readiness']);
        self::assertSame('UNBOUND', $unbound['binding_state']);
        self::assertNull($unbound['customer_id']);
    }

    private function classifier(): CustomerIdentityReadiness
    {
        return new CustomerIdentityReadiness(new CustomerImportNormalizer);
    }

    private function source(array $values = [], array $types = [], int $rowNumber = 4): array
    {
        return [
            'row_number' => $rowNumber,
            'values' => array_replace(['CustomerID' => 'SYNTHETIC-001', 'Name' => 'Synthetic Customer', 'Phone' => '0001234567'], $values),
            'types' => $types,
        ];
    }

    private function customer(array $overrides = []): array
    {
        return array_replace(['id' => 41, 'legacy_customer_id' => 'SYNTHETIC-001', 'name' => 'Synthetic Customer', 'phone' => '0001234567'], $overrides);
    }

    private function binding(array $source, array $overrides = []): array
    {
        $row = $this->classifier()->assess([$source], databaseChecked: true)['rows'][0];

        return array_replace([
            'source_system' => CustomerIdentityReadiness::SOURCE_SYSTEM,
            'legacy_customer_id' => $row['identity']['CustomerID'],
            'customer_id' => 41,
            'identity_fingerprint' => $row['identity_fingerprint'],
        ], $overrides);
    }

    private function assertIssue(array $row, string $code, string $field, string $severity = 'error'): void
    {
        $matches = array_filter($row['issues'], static fn (array $issue): bool => $issue['code'] === $code
            && $issue['field'] === $field && $issue['severity'] === $severity);

        self::assertNotEmpty($matches, 'Expected '.$severity.' issue '.$code.' for '.$field.'.');
        foreach ($row['issues'] as $issue) {
            self::assertSame(['code', 'field', 'message', 'severity'], array_keys($issue));
            self::assertContains($issue['field'], ['CustomerID', 'Name', 'Phone']);
        }
    }
}
