<?php

use App\Models\MeterInstallation;
use App\Models\User;
use App\Services\ReadingService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccountSnapshotDatabase;

require dirname(__DIR__, 2).'/vendor/autoload.php';

try {
    $request = json_decode((string) fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
    AccountSnapshotDatabase::boot($request['configuration']);
    $actor = User::query()->findOrFail($request['actor']);
    if ($actor->name !== $request['marker']) {
        throw new RuntimeException('Discovery worker ownership mismatch.');
    }
    config(['sms.send.bill_issued' => false]);
    $emit = function (array $data): void {
        echo json_encode($data, JSON_THROW_ON_ERROR)."\n";
        flush();
    };
    $pid = (int) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
    $emit(['event' => 'starting', 'pid' => $pid]);
    DB::beginTransaction();
    $bill = app(ReadingService::class)->record(MeterInstallation::findOrFail($request['installation']),
        CarbonImmutable::parse($request['period']), CarbonImmutable::parse($request['period'])->addDays(3), '10', $actor);
    if ($request['hold']) {
        $emit(['event' => 'holding', 'pid' => $pid, 'bill' => $bill->id]);
        stream_set_timeout(STDIN, 12);
        if (trim((string) fgets(STDIN)) !== 'release') {
            throw new RuntimeException('Discovery release missing.');
        }
    }
    DB::commit();
    $emit(['event' => 'done', 'pid' => $pid, 'bill' => $bill->id]);
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e).': '.$e->getMessage()."\n");
    exit(1);
}
