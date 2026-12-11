<?php

use App\Mpesa\StatementReader;
use Tests\TestCase;

// A payment's date decides its month in every report: a date that cannot be read is skipped and counted, never
// guessed. The free-form parser read junk as the moment of the upload.

uses(TestCase::class);

beforeEach(function () {
    config(['app.business_timezone' => 'Africa/Nairobi']);
    $this->path = (string) tempnam(sys_get_temp_dir(), 'statement');
    $this->read = function (string $date): array {
        file_put_contents($this->path, "Receipt No.,Completion Time,Details,Paid In,A/C No.\nQK00000001,\"{$date}\",Pay Bill,50,CUS-1\n");

        return (new StatementReader)->read($this->path, 100);
    };
});

afterEach(fn () => unlink($this->path));

it('skips a row whose date is not a whole day, rather than guess', function (string $date) {
    $statement = ($this->read)($date);

    expect($statement['rows'])->toBe([])->and($statement['skipped'])->toBe(['no readable date' => 1]);
})->with(['x', 'now', 'today', '10:00', '-', 'n/a', '45966.41', '1765432100', '2026-11', 'Nov 2026', '05-11-26', '2026-02-30', '0000-00-00',
    '2026-11-05x', '1926-11-05T10:00:00', '+1 day', 'Friday']);

it('still reads a day written out', function (string $date, string $time) {
    $statement = ($this->read)($date);

    expect($statement['rows'])->toHaveCount(1)
        ->and($statement['rows'][0]['paid_at']->setTimezone('Africa/Nairobi')->format('Y-m-d H:i'))->toBe('2026-11-05 '.$time);
})->with([
    ['05/11/2026', '00:00'], ['5/11/2026 8:05', '08:05'], ['05-11-2026 10:00:00', '10:00'], ['20261105100000', '10:00'],
    ['5 Nov 2026', '00:00'], ['05-Nov-26', '00:00'], ['05-NOV-2026 10:15', '10:15'], ['Nov 5, 2026', '00:00'], ['5 November 2026 10:00', '10:00'],
    ['Thursday, 5 November 2026', '00:00'], ['Thu Nov 5 10:00:00 2026', '10:00'], ['20261105', '00:00'], ['05.11.2026', '00:00'],
    ['05-11-2026 02:00 PM', '14:00'], ['2026-11-05T10:00:00', '10:00'], ['2026-11-05T07:00:00Z', '10:00'], ['2026-11-05 10:00:00+03:00', '10:00'],
    ['2026-11-05 10:00 EAT', '10:00'], ['2026-11-05 10:00:00.000', '10:00'],
]);
