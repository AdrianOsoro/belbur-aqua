<?php

namespace App\Imports\Customers;

/**
 * Applies the approved Stage B source mapping without changing the frozen Phase 1 classifications.
 * READY means eligible for an immutable service-import plan, never authorization to write.
 *
 * @phpstan-type ServiceIssue array{code:string,field:string,message:string,severity:string}
 * @phpstan-type ServicePayload array{connection_date:string,meter_number:string,initial_reading:string,connection_status:string,zone:?string,address:?string,disconnection:?array{date:string,reason:?string,notes:?string},reconnection:?array{date:string,notes:?string}}
 */
final class CustomerServiceImportReadiness
{
    public const POLICY_VERSION = 'customer-service-readiness-v1';

    /**
     * @param  array<string, ?string>  $values
     * @return array{readiness:'READY'|'REVIEW_REQUIRED'|'BLOCKED',payload:?ServicePayload,issues:list<ServiceIssue>}
     */
    public function assess(array $values, bool $identityReady, bool $duplicateMeter = false, bool $existingMeter = false): array
    {
        $issues = [];
        $add = static function (string $code, string $field, string $message, string $severity = 'review') use (&$issues): void {
            $issues[] = ['code' => $code, 'field' => $field, 'message' => $message, 'severity' => $severity];
        };

        if (! $identityReady) {
            $add('IDENTITY_NOT_BOUND', 'CustomerID', 'A verified imported customer identity is required before its service can be planned.', 'blocked');
        }

        if ($duplicateMeter) {
            $add('DUPLICATE_METER', 'MeterNo', 'This meter is assigned to multiple source rows. Resolve ownership manually; no reassignment will occur.', 'blocked');
        }

        if ($existingMeter) {
            $add('EXISTING_METER', 'MeterNo', 'This meter already exists in the application. Review its ownership and installation; it will not be adopted.', 'blocked');
        }

        foreach (['ConnectionDate', 'MeterNo', 'OpeningReading', 'Status'] as $field) {
            if (($values[$field] ?? null) === null || $values[$field] === '') {
                $add('REQUIRED_SERVICE_FIELD', $field, "A verified {$field} is required to create the connection and meter installation.");
            }
        }

        $date = $values['ConnectionDate'] ?? null;
        $meter = $values['MeterNo'] ?? null;
        $reading = $values['OpeningReading'] ?? null;
        $status = $values['Status'] ?? null;
        $disconnectedAt = $values['DisconnectedDate'] ?? null;
        $reconnectedAt = $values['ReconnectedDate'] ?? null;

        if ($date !== null && ! $this->validDate($date)) {
            $add('INVALID_CONNECTION_DATE', 'ConnectionDate', 'ConnectionDate must be a valid ISO date and is used as both connection and meter installation date.');
        }
        if ($meter !== null && (mb_strlen($meter) > 50 || trim($meter) !== $meter || $meter === '' || preg_match('/\A0+\z/', $meter) === 1)) {
            $add('INVALID_METER_NUMBER', 'MeterNo', 'MeterNo must be a non-placeholder identifier of at most 50 characters with no surrounding whitespace.');
        }
        if ($reading !== null && ! preg_match('/\A(?:0|[1-9][0-9]{0,7})\.[0-9]{4}\z/', $reading)) {
            $add('INVALID_INSTALLATION_BASELINE', 'OpeningReading', 'OpeningReading must be a normalized non-negative meter baseline with four decimal places.');
        }
        if ($status !== null && ! in_array($status, ['ACTIVE', 'DISCONNECTED'], true)) {
            $add('SERVICE_STATUS_REVIEW', 'Status', 'Only ACTIVE and DISCONNECTED source services map directly; PENDING or CLOSED require manual service review.');
        }
        if (($values['Address'] ?? null) === '0') {
            $add('ADDRESS_POLICY_UNRESOLVED', 'Address', 'The source zero address requires manual review and will not be imported as a verified address.');
        }
        foreach (['DisconnectedDate' => $disconnectedAt, 'ReconnectedDate' => $reconnectedAt] as $field => $eventDate) {
            if ($eventDate !== null && ! $this->validDate($eventDate)) {
                $add('INVALID_STATUS_EVENT_DATE', $field, "{$field} must be a valid ISO date.");
            }
            if ($date !== null && $eventDate !== null && strcmp($eventDate, $date) < 0) {
                $add('SERVICE_EVENT_BEFORE_CONNECTION', $field, 'A service status event cannot precede the connection and meter installation date.');
            }
        }
        if ($disconnectedAt === null && $reconnectedAt !== null) {
            $add('RECONNECTION_WITHOUT_DISCONNECTION', 'ReconnectedDate', 'A reconnection date without a corresponding disconnection requires manual review.');
        }
        if ($disconnectedAt !== null && $reconnectedAt !== null && strcmp($reconnectedAt, $disconnectedAt) < 0) {
            $add('INVALID_SERVICE_EVENT_ORDER', 'ReconnectedDate', 'ReconnectedDate cannot precede DisconnectedDate.');
        }
        if ($status === 'DISCONNECTED' && $disconnectedAt === null) {
            $add('MISSING_DISCONNECTION_DATE', 'DisconnectedDate', 'A disconnected service requires a verified effective date.');
        }
        if ($status === 'DISCONNECTED' && $reconnectedAt !== null) {
            $add('SERVICE_STATUS_MISMATCH', 'Status', 'A source service marked DISCONNECTED cannot also have a later reconnection in this one-cycle source mapping.');
        }
        if ($status === 'ACTIVE' && $disconnectedAt !== null && $reconnectedAt === null) {
            $add('MISSING_RECONNECTION_DATE', 'ReconnectedDate', 'An ACTIVE service with a recorded disconnection requires its verified reconnection date.');
        }

        $blocked = array_filter($issues, static fn (array $issue): bool => $issue['severity'] === 'blocked') !== [];
        if ($blocked) {
            return ['readiness' => 'BLOCKED', 'payload' => null, 'issues' => $issues];
        }
        if ($issues !== []) {
            return ['readiness' => 'REVIEW_REQUIRED', 'payload' => null, 'issues' => $issues];
        }

        $payload = [
            'connection_date' => $date,
            'meter_number' => $meter,
            'initial_reading' => $reading,
            'connection_status' => $status,
            'zone' => $values['Zone'] ?? null,
            'address' => $values['Address'] ?? null,
            'disconnection' => $disconnectedAt === null ? null : [
                'date' => $disconnectedAt,
                'reason' => $values['DisconnectedReason'] ?? null,
                'notes' => $this->eventNotes($values),
            ],
            'reconnection' => $reconnectedAt === null ? null : [
                'date' => $reconnectedAt,
                'notes' => $this->eventNotes($values),
            ],
        ];

        return ['readiness' => 'READY', 'payload' => $payload, 'issues' => []];
    }

    private function validDate(string $date): bool
    {
        return preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $date, $parts) === 1
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }

    /** @param array<string, ?string> $values */
    private function eventNotes(array $values): ?string
    {
        $parts = [];
        foreach (['DisconnectedBy', 'DisconnectedNote'] as $field) {
            $value = $values[$field] ?? null;
            if ($value !== null && $value !== '') {
                $parts[] = $field.': '.$value;
            }
        }

        return $parts === [] ? null : implode("\n", $parts);
    }
}
