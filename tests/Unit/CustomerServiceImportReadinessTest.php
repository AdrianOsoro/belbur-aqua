<?php

use App\Imports\Customers\CustomerServiceImportReadiness;

function customerServiceImportValues(array $overrides = []): array
{
    return array_replace([
        'CustomerID' => '9100000000001',
        'Name' => 'Synthetic service customer',
        'MeterNo' => 'MTR-1001',
        'Phone' => '0700000000',
        'Zone' => 'North',
        'Address' => 'Synthetic address',
        'ConnectionDate' => '2024-01-15',
        'OpeningReading' => '123.4500',
        'OpeningArrears' => '0.00',
        'Status' => 'ACTIVE',
        'DisconnectedDate' => null,
        'DisconnectedReason' => null,
        'ReconnectedDate' => null,
        'DisconnectedBy' => null,
        'DisconnectedNote' => null,
    ], $overrides);
}

it('maps the approved date and reading values to an initial service payload', function () {
    $result = (new CustomerServiceImportReadiness)->assess(customerServiceImportValues(), true);

    expect($result['readiness'])->toBe('READY')
        ->and($result['payload'])->toMatchArray([
            'connection_date' => '2024-01-15',
            'meter_number' => 'MTR-1001',
            'initial_reading' => '123.4500',
            'connection_status' => 'ACTIVE',
            'zone' => 'North',
            'address' => 'Synthetic address',
            'disconnection' => null,
            'reconnection' => null,
        ]);
});

it('preserves a verified disconnection and reconnection as ordered history', function () {
    $result = (new CustomerServiceImportReadiness)->assess(customerServiceImportValues([
        'DisconnectedDate' => '2024-05-01',
        'DisconnectedReason' => 'Synthetic reason',
        'DisconnectedBy' => 'Legacy operator',
        'DisconnectedNote' => 'Synthetic note',
        'ReconnectedDate' => '2024-06-01',
    ]), true);

    expect($result['readiness'])->toBe('READY')
        ->and($result['payload']['disconnection'])->toBe([
            'date' => '2024-05-01',
            'reason' => 'Synthetic reason',
            'notes' => "DisconnectedBy: Legacy operator\nDisconnectedNote: Synthetic note",
        ])
        ->and($result['payload']['reconnection'])->toBe([
            'date' => '2024-06-01',
            'notes' => "DisconnectedBy: Legacy operator\nDisconnectedNote: Synthetic note",
        ]);
});

it('keeps missing dates, inconsistent status history and ambiguous states in review', function (array $values, string $code) {
    $result = (new CustomerServiceImportReadiness)->assess(customerServiceImportValues($values), true);

    expect($result['readiness'])->toBe('REVIEW_REQUIRED')
        ->and($result['payload'])->toBeNull()
        ->and(array_column($result['issues'], 'code'))->toContain($code);
})->with([
    'disconnected without date' => [['Status' => 'DISCONNECTED'], 'MISSING_DISCONNECTION_DATE'],
    'active after disconnect without reconnect date' => [['DisconnectedDate' => '2024-05-01'], 'MISSING_RECONNECTION_DATE'],
    'reconnection without disconnect' => [['ReconnectedDate' => '2024-06-01'], 'RECONNECTION_WITHOUT_DISCONNECTION'],
    'unsupported pending status' => [['Status' => 'PENDING'], 'SERVICE_STATUS_REVIEW'],
    'placeholder zero address' => [['Address' => '0'], 'ADDRESS_POLICY_UNRESOLVED'],
    'event before installation' => [['DisconnectedDate' => '2023-12-31', 'Status' => 'DISCONNECTED'], 'SERVICE_EVENT_BEFORE_CONNECTION'],
]);

it('blocks missing identity bindings and meter ownership conflicts without creating a payload', function (array $flags, string $code) {
    $result = (new CustomerServiceImportReadiness)->assess(customerServiceImportValues(), ...$flags);

    expect($result['readiness'])->toBe('BLOCKED')
        ->and($result['payload'])->toBeNull()
        ->and(array_column($result['issues'], 'code'))->toContain($code);
})->with([
    'identity missing' => [[false], 'IDENTITY_NOT_BOUND'],
    'duplicate meter' => [[true, true], 'DUPLICATE_METER'],
    'meter already exists' => [[true, false, true], 'EXISTING_METER'],
]);
