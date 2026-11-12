<?php

namespace App\Http\Controllers;

use App\Models\BackupReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * The backup tool's report after each run (deploy/backup/belbur-backup.sh today, a Rust tool later).
 * Off unless BACKUP_REPORT_TOKEN is set; the URL carries that secret. The app only records the report:
 * it never runs, reads or restores a backup.
 */
class BackupReportController extends Controller
{
    public function __invoke(Request $request, string $token): JsonResponse
    {
        $expected = (string) config('backup.report_token');
        abort_if(strlen($expected) < 32 || ! hash_equals($expected, $token), 404);

        $data = $request->validate([
            'kind' => ['required', Rule::in([BackupReport::BACKUP, BackupReport::RESTORE_CHECK])],
            'status' => ['required', Rule::in([BackupReport::OK, BackupReport::FAILED])],
            'source' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9 ._-]*$/'],
            'started_at' => ['nullable', 'date'],
            'finished_at' => ['nullable', 'date'],
            'size_bytes' => ['nullable', 'integer', 'min:0'],
            'location' => ['nullable', 'string', 'max:500'],
            'detail' => ['nullable', 'string', 'max:4000'],
        ]);

        $report = BackupReport::query()->create([
            'kind' => $data['kind'],
            'status' => $data['status'],
            'source' => $data['source'] ?? 'unknown',
            'started_at' => isset($data['started_at']) ? Carbon::parse($data['started_at']) : null,
            // Never in the future, so a wrong server clock cannot hide a missing backup for days.
            'finished_at' => isset($data['finished_at']) ? Carbon::parse($data['finished_at'])->min(now()) : now(),
            'size_bytes' => $data['size_bytes'] ?? null,
            'location' => $data['location'] ?? null,
            'detail' => $data['detail'] ?? null,
        ]);

        return response()->json(['recorded' => $report->id], 201);
    }
}
