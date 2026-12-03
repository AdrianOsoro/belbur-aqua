<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Excel workbooks of reports, laid out by report-xlsx (belbur-aqua-rust): a title and period, a bold frozen header,
 * amounts as numbers shown "KES 1,234.50", real dates, SUM totals, a filter and an "About this report" sheet. The
 * reports themselves (App\Queries\ReportWorkbooks) are worked out here, from the same queries as their CSVs.
 *
 * Optional (config billing.report_xlsx_binary): without it, the Download Excel buttons are not shown and the CSVs
 * work as before.
 *
 * The spec goes to the tool on stdin (it carries customers' names, as the CSV does) and the workbook comes back
 * in a private temporary file, read and deleted before the response is sent: nothing is left on the server.
 */
final class ReportXlsx
{
    /** The spec format report-xlsx 0.1 reads. */
    public const FORMAT = 1;

    public const CONTENT_TYPE = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    public static function binary(): string
    {
        return (string) config('billing.report_xlsx_binary');
    }

    public static function installed(): bool
    {
        return is_file(self::binary()) && is_executable(self::binary());
    }

    /**
     * The whole spec: the report, with the format and who asked for it when.
     *
     * @param  array{title: string, period: string, about: list<string>, sheets: list<array<string, mixed>>}  $report
     * @return array<string, mixed>
     */
    public static function spec(array $report, ?User $by): array
    {
        return ['format' => self::FORMAT] + $report + [
            'generated_at' => BusinessDate::now()->format('Y-m-d\TH:i:s'),
            'generated_by' => $by !== null ? (string) $by->name : 'Belbur Aqua',
        ];
    }

    /**
     * The workbook's bytes.
     *
     * @param  array<string, mixed>  $spec
     */
    public static function workbook(array $spec): string
    {
        if (! self::installed()) {
            throw new RuntimeException('report-xlsx is not installed at '.self::binary().': run deploy/fetch-rust-tools.sh report-xlsx.');
        }
        $path = tempnam(sys_get_temp_dir(), 'belbur-xlsx-');
        if ($path === false) {
            throw new RuntimeException('Could not make a temporary file for the workbook.');
        }
        try {
            $result = Process::input(json_encode($spec, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))->timeout(120)
                ->run([self::binary(), '--json', '-', $path]);
            $bytes = $result->successful() ? file_get_contents($path) : false;
            // A workbook is a zip: anything else is not one, whatever the exit code said.
            if ($bytes === false || ! str_starts_with($bytes, "PK\x03\x04")) {
                throw new RuntimeException('report-xlsx could not make the workbook (exit '.$result->exitCode().'): '.mb_substr(trim($result->errorOutput()), 0, 500));
            }

            return $bytes;
        } finally {
            @unlink($path);
        }
    }

    /**
     * The report as a workbook download, or null (logged) when it could not be made: the caller says so and
     * the CSV is still there.
     *
     * @param  array{title: string, period: string, about: list<string>, sheets: list<array<string, mixed>>}  $report
     */
    public static function download(string $filename, array $report, ?User $by): ?StreamedResponse
    {
        try {
            $bytes = self::workbook(self::spec($report, $by));
        } catch (RuntimeException $failed) {
            Log::error('An Excel report could not be made.', ['file' => $filename, 'exception' => $failed->getMessage()]);

            return null;
        }

        return response()->streamDownload(static function () use ($bytes): void {
            echo $bytes;
        }, $filename, ['Content-Type' => self::CONTENT_TYPE]);
    }
}
