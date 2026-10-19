<?php

namespace App\Imports\Customers;

/**
 * Assesses identity evidence only, using supplied snapshots rather than database access.
 * READY means eligible for a separate creation plan, not authorization to execute it.
 *
 * @phpstan-type Identity array{CustomerID:?string,Name:?string,Phone:?string}
 * @phpstan-type IdentityIssue array{code:string,field:string,message:string,severity:string}
 * @phpstan-type IdentityRow array{source_row:int,identity_readiness:string,identity_fingerprint:string,identity:Identity,issues:list<IdentityIssue>,binding_state:string,customer_id:?int}
 * @phpstan-type CustomerContext array{id:int,legacy_customer_id:?string,name:string,phone:?string,migration_hold?:bool}
 * @phpstan-type BindingContext array{source_system:string,legacy_customer_id:string,customer_id:int,identity_fingerprint:string}
 */
final class CustomerIdentityReadiness
{
    public const POLICY_VERSION = 'customer-identity-v1';

    public const SOURCE_SYSTEM = 'belbur-google-customers';

    public const STATES = ['READY', 'REVIEW_REQUIRED', 'BLOCKED'];

    private const IDENTITY_FIELDS = ['CustomerID', 'Name', 'Phone'];

    public function __construct(
        private readonly CustomerImportNormalizer $normalizer,
    ) {}

    /**
     * Rows must already have passed the source reader's structural and security checks.
     * Context values are current scalar snapshots, not source cells to normalize again.
     * customer_id is exposed only for a receipt whose current target identity is consistent.
     * NOT_CHECKED means binding checks were skipped; UNBOUND means no receipt matched.
     * Migration hold and customer status are deliberately outside this identity policy.
     *
     * @param  array<array-key, array{row_number:int,values:array<string,?string>,types:array<string,string>}>  $sourceRows
     * @param  array<array-key, CustomerContext>  $customers
     * @param  array<array-key, BindingContext>  $bindings
     * @return array{rows:list<IdentityRow>,summary:array{total:int,ready:int,review_required:int,blocked:int,source_ready:int},database_checked:bool}
     */
    public function assess(array $sourceRows, array $customers = [], array $bindings = [], bool $databaseChecked = false): array
    {
        $identityKeys = array_fill_keys(self::IDENTITY_FIELDS, true);
        $rows = $idCounts = [];

        foreach ($sourceRows as $sourceRow) {
            // Never feed service evidence or Phase 1's global issues into identity classification.
            $result = $this->normalizer->normalize(
                array_intersect_key($sourceRow['values'], $identityKeys),
                array_intersect_key($sourceRow['types'], $identityKeys),
            );
            $identity = [
                'CustomerID' => $result['normalized']['CustomerID'],
                'Name' => $result['normalized']['Name'],
                'Phone' => $result['normalized']['Phone'],
            ];
            $rows[] = [
                'source_row' => $sourceRow['row_number'],
                'identity_readiness' => 'READY',
                'identity_fingerprint' => $this->fingerprint($identity),
                'identity' => $identity,
                'issues' => array_values(array_filter($result['issues'], static fn (array $issue): bool => isset($identityKeys[$issue['field']]))),
                'binding_state' => 'NOT_CHECKED',
                'customer_id' => null,
            ];
            if ($identity['CustomerID'] !== null) {
                $key = 'legacy:'.$identity['CustomerID'];
                $idCounts[$key] = ($idCounts[$key] ?? 0) + 1;
            }
        }

        $customersById = $customersByLegacy = $customersByPair = $bindingsByLegacy = [];
        if ($databaseChecked) {
            foreach ($customers as $customer) {
                $customersById['customer:'.$customer['id']][] = $customer;
                if ($customer['legacy_customer_id'] !== null) {
                    $customersByLegacy['legacy:'.$customer['legacy_customer_id']][] = $customer;
                }
                if ($customer['phone'] !== null) {
                    $customersByPair[$this->pair($customer['name'], $customer['phone'])][] = $customer;
                }
            }
            foreach ($bindings as $binding) {
                if ($binding['source_system'] === self::SOURCE_SYSTEM) {
                    $bindingsByLegacy['legacy:'.$binding['legacy_customer_id']][] = $binding;
                }
            }
        }

        $summary = ['total' => count($rows), 'ready' => 0, 'review_required' => 0, 'blocked' => 0, 'source_ready' => 0];
        foreach ($rows as &$row) {
            $legacy = $row['identity']['CustomerID'];
            if ($legacy !== null && $idCounts['legacy:'.$legacy] > 1) {
                $row['issues'][] = $this->issue('DUPLICATE_CUSTOMER_ID', 'CustomerID', 'This canonical customer ID occurs in multiple source rows. All occurrences require resolution.');
            }

            if ($this->hasErrors($row['issues'])) {
                $row['identity_readiness'] = 'BLOCKED';
            } else {
                $summary['source_ready']++;
                if (! $databaseChecked) {
                    $row['identity_readiness'] = 'REVIEW_REQUIRED';
                    $row['issues'][] = $this->issue('TARGET_DATABASE_NOT_CHECKED', 'CustomerID', 'The target database has not been checked. Source validity alone does not establish creation readiness.', 'warning');
                } else {
                    $row = $this->assessTarget($row, $customersById, $customersByLegacy, $customersByPair, $bindingsByLegacy);
                }
            }
            match ($row['identity_readiness']) {
                'READY' => $summary['ready']++,
                'REVIEW_REQUIRED' => $summary['review_required']++,
                'BLOCKED' => $summary['blocked']++,
                default => throw new \LogicException('Unknown identity readiness state.'),
            };
        }
        unset($row);

        return ['rows' => $rows, 'summary' => $summary, 'database_checked' => $databaseChecked];
    }

    /**
     * @param  IdentityRow  $row
     * @param  array<string, list<CustomerContext>>  $customersById
     * @param  array<string, list<CustomerContext>>  $customersByLegacy
     * @param  array<string, list<CustomerContext>>  $customersByPair
     * @param  array<string, list<BindingContext>>  $bindingsByLegacy
     * @return IdentityRow
     */
    private function assessTarget(array $row, array $customersById, array $customersByLegacy, array $customersByPair, array $bindingsByLegacy): array
    {
        $identity = $row['identity'];
        $legacyKey = 'legacy:'.$identity['CustomerID'];
        $row['binding_state'] = 'UNBOUND';
        $receipts = $bindingsByLegacy[$legacyKey] ?? [];
        if ($receipts !== []) {
            $row = $this->assessBinding($row, $receipts, $customersById);
        }

        foreach ($customersByLegacy[$legacyKey] ?? [] as $customer) {
            if ($row['customer_id'] === null || $customer['id'] !== $row['customer_id']) {
                $row['identity_readiness'] = 'BLOCKED';
                $row['issues'][] = $this->issue('EXISTING_CUSTOMER_ID', 'CustomerID', 'An existing customer has this legacy ID without a consistent binding to that customer. No record will be adopted or overwritten.');
                break;
            }
        }

        if ($identity['Phone'] !== null) {
            foreach ($customersByPair[$this->pair($identity['Name'], $identity['Phone'])] ?? [] as $customer) {
                if ($customer['legacy_customer_id'] !== $identity['CustomerID'] && $customer['id'] !== $row['customer_id']) {
                    if ($row['identity_readiness'] !== 'BLOCKED') {
                        $row['identity_readiness'] = 'REVIEW_REQUIRED';
                    }
                    $row['issues'][] = $this->issue('POSSIBLE_CUSTOMER_MATCH', 'CustomerID', 'Another existing customer has the same case-folded name and exact phone. Review the identity; no automatic adoption or merge is allowed.', 'warning');
                    break;
                }
            }
        }

        return $row;
    }

    /**
     * @param  IdentityRow  $row
     * @param  list<BindingContext>  $receipts
     * @param  array<string, list<CustomerContext>>  $customersById
     * @return IdentityRow
     */
    private function assessBinding(array $row, array $receipts, array $customersById): array
    {
        if (count($receipts) !== 1) {
            return $this->blockBinding($row, 'BINDING_CONFLICT', 'Multiple bindings claim this source identity. A unique binding must be established manually.');
        }

        $receipt = $receipts[0];
        if ($receipt['identity_fingerprint'] !== $row['identity_fingerprint']) {
            return $this->blockBinding($row, 'BINDING_CONFLICT', 'The binding records a different source identity fingerprint. Review the change; no customer will be adopted or overwritten.');
        }

        $targets = $customersById['customer:'.$receipt['customer_id']] ?? [];
        if (count($targets) !== 1) {
            return $this->blockBinding($row, 'BINDING_CONFLICT', 'The binding target is missing or ambiguous in the checked customer snapshot. No replacement customer will be created.');
        }

        $customer = $targets[0];
        $currentIdentity = ['CustomerID' => $customer['legacy_customer_id'], 'Name' => $customer['name'], 'Phone' => $customer['phone']];
        if ($currentIdentity !== $row['identity']) {
            return $this->blockBinding($row, 'DRIFT_REVIEW', 'The bound customer\'s current identity differs from the recorded source identity. Review the drift; no identity or migration state will be restored.');
        }

        $row['binding_state'] = 'MATCHING_BINDING';
        $row['customer_id'] = $customer['id'];
        $row['identity_readiness'] = 'REVIEW_REQUIRED';
        $row['issues'][] = $this->issue('MATCHING_BINDING', 'CustomerID', 'A matching binding and consistent customer already exist. This is not readiness to create another customer or authorization to modify the existing one.', 'warning');

        return $row;
    }

    /**
     * @param  IdentityRow  $row
     * @return IdentityRow
     */
    private function blockBinding(array $row, string $state, string $message): array
    {
        $row['binding_state'] = $state;
        $row['identity_readiness'] = 'BLOCKED';
        $row['customer_id'] = null;
        $row['issues'][] = $this->issue($state, 'CustomerID', $message);

        return $row;
    }

    /** @param Identity $identity */
    private function fingerprint(array $identity): string
    {
        return hash('sha256', json_encode([self::POLICY_VERSION, self::SOURCE_SYSTEM, $identity], JSON_THROW_ON_ERROR));
    }

    private function pair(string $name, string $phone): string
    {
        return json_encode([mb_convert_case($name, MB_CASE_FOLD, 'UTF-8'), $phone], JSON_THROW_ON_ERROR);
    }

    /** @param list<IdentityIssue> $issues */
    private function hasErrors(array $issues): bool
    {
        foreach ($issues as $issue) {
            if ($issue['severity'] === 'error') {
                return true;
            }
        }

        return false;
    }

    /** @return IdentityIssue */
    private function issue(string $code, string $field, string $message, string $severity = 'error'): array
    {
        return ['code' => $code, 'field' => $field, 'message' => $message, 'severity' => $severity];
    }
}
