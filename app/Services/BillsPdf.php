<?php

namespace App\Services;

use App\Queries\BillingDocuments;
use App\Support\BillPrintout;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * A month's water bills (optionally one zone) as one PDF, made on the server by Typst (a typesetter written in
 * Rust; deploy/fetch-typst.sh installs it). The browser printout comes in parts of 150 because a whole month was
 * too much for a phone or an old computer to print; a PDF has no such limit. The words are BillPrintout's, the
 * same as the printout; resources/typst/bills.typ only lays them out.
 *
 * Optional: without Typst (config billing.typst_binary) the printout in the browser is used as before.
 */
final class BillsPdf
{
    public function __construct(private readonly BillingDocuments $documents) {}

    public function binary(): string
    {
        return (string) config('billing.typst_binary');
    }

    public function installed(): bool
    {
        return is_file($this->binary()) && is_executable($this->binary());
    }

    /**
     * What Typst is given: the business letterhead and every bill's printed words, in delivery order.
     *
     * @return array{title: string, month: string, logo: string|null, business: array{name: string, slogan: string|null, lines: list<mixed>}, bills: list<array<string, mixed>>}
     */
    public function data(CarbonInterface $month, ?string $zone): array
    {
        $business = config('billing.business');

        return [
            'title' => 'Water bills · '.$month->format('F Y').($zone !== null ? ' · '.$zone : ''),
            'month' => $month->format('F Y'),
            'logo' => null,
            'business' => [
                'name' => (string) ($business['name'] ?? config('app.name')),
                'slogan' => filled($business['slogan'] ?? null) ? (string) $business['slogan'] : null,
                'lines' => array_values(array_filter([
                    $business['address'] ?? null, $business['phone'] ?? null, $business['email'] ?? null,
                    filled($business['kra_pin'] ?? null) ? 'KRA PIN '.$business['kra_pin'] : null,
                ], fn ($line) => filled($line))),
            ],
            // Every bill of the month in one document (no parts), in the walking order they are delivered in.
            'bills' => array_values(array_map(fn (array $document): array => BillPrintout::of($document), $this->documents->billsForMonth($month, $zone))),
        ];
    }

    /**
     * Make the PDF and return its path (a temporary file: the caller sends it and deletes it).
     */
    public function make(CarbonInterface $month, ?string $zone = null): string
    {
        if (! $this->installed()) {
            throw new RuntimeException('Typst is not installed at '.$this->binary().': run deploy/fetch-typst.sh.');
        }
        // A private folder per run: Typst reads only from it (its --root), so nothing else on the server is reachable.
        $root = sys_get_temp_dir().'/belbur-bills-'.bin2hex(random_bytes(8));
        if (! mkdir($root, 0700)) {
            throw new RuntimeException('Could not make a folder for the bills PDF.');
        }
        try {
            $data = $this->data($month, $zone);
            $logo = public_path('images/brand/logo.png');
            if (is_file($logo) && copy($logo, $root.'/logo.png')) {
                $data['logo'] = 'logo.png';
            }
            file_put_contents($root.'/data.json', json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            copy(resource_path('typst/bills.typ'), $root.'/bills.typ');
            $result = Process::path($root)->timeout(300)
                ->run([$this->binary(), 'compile', '--root', $root, '--input', 'data=data.json', 'bills.typ', 'bills.pdf']);
            if (! $result->successful() || ! is_file($root.'/bills.pdf')) {
                throw new RuntimeException('Typst could not make the bills PDF: '.mb_substr(trim($result->errorOutput()), 0, 500));
            }
            $pdf = tempnam(sys_get_temp_dir(), 'bills-pdf-');
            if ($pdf === false || ! rename($root.'/bills.pdf', $pdf)) {
                throw new RuntimeException('Could not keep the bills PDF.');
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
