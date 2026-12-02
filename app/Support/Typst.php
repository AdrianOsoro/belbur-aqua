<?php

namespace App\Support;

use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Runs Typst (a typesetter written in Rust; deploy/fetch-typst.sh installs it) on one of the layouts in
 * resources/typst, for the PDFs made on the server: a month's bills (BillsPdf) and statements (StatementsPdf).
 * Each PDF is made in its own private temporary folder (Typst's --root), so Typst reads nothing else on the server.
 *
 * Optional (config billing.typst_binary): without it the browser printouts are used, as before.
 */
final class Typst
{
    public static function binary(): string
    {
        return (string) config('billing.typst_binary');
    }

    public static function installed(): bool
    {
        return is_file(self::binary()) && is_executable(self::binary());
    }

    /**
     * The letterhead every PDF carries (config billing.business), as the layouts take it.
     *
     * @return array{name: string, slogan: string|null, lines: list<string>}
     */
    public static function business(): array
    {
        $business = (array) config('billing.business');
        $lines = [];
        foreach ([$business['address'] ?? null, $business['phone'] ?? null, $business['email'] ?? null] as $line) {
            if (filled($line)) {
                $lines[] = (string) $line;
            }
        }
        if (filled($business['kra_pin'] ?? null)) {
            $lines[] = 'KRA PIN '.$business['kra_pin'];
        }

        return [
            'name' => (string) ($business['name'] ?? config('app.name')),
            'slogan' => filled($business['slogan'] ?? null) ? (string) $business['slogan'] : null,
            'lines' => $lines,
        ];
    }

    /**
     * Lay $data out with resources/typst/$layout and return the PDF's path (a temporary file: the caller sends it
     * and deletes it). $data gets 'business' and 'logo' added.
     *
     * @param  array<string, mixed>  $data
     */
    public static function pdf(string $layout, array $data): string
    {
        if (! self::installed()) {
            throw new RuntimeException('Typst is not installed at '.self::binary().': run deploy/fetch-typst.sh.');
        }
        $root = sys_get_temp_dir().'/belbur-typst-'.bin2hex(random_bytes(8));
        if (! mkdir($root, 0700)) {
            throw new RuntimeException('Could not make a folder for the PDF.');
        }
        try {
            $data['business'] = self::business();
            $data['logo'] = null;
            $logo = public_path('images/brand/logo.png');
            if (is_file($logo) && copy($logo, $root.'/logo.png')) {
                $data['logo'] = 'logo.png';
            }
            file_put_contents($root.'/data.json', json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            copy(resource_path('typst/common.typ'), $root.'/common.typ');
            copy(resource_path('typst/'.$layout), $root.'/'.$layout);
            $result = Process::path($root)->timeout(300)
                ->run([self::binary(), 'compile', '--root', $root, '--input', 'data=data.json', $layout, 'out.pdf']);
            if (! $result->successful() || ! is_file($root.'/out.pdf')) {
                throw new RuntimeException('Typst could not make the PDF: '.mb_substr(trim($result->errorOutput()), 0, 500));
            }
            $pdf = tempnam(sys_get_temp_dir(), 'belbur-pdf-');
            if ($pdf === false || ! rename($root.'/out.pdf', $pdf)) {
                throw new RuntimeException('Could not keep the PDF.');
            }

            return $pdf;
        } finally {
            foreach (glob($root.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($root);
        }
    }
}
