<?php

namespace App\Services;

use App\Queries\BillingDocuments;
use App\Support\BillPrintout;
use App\Support\Typst;
use Carbon\CarbonInterface;

/**
 * A month's water bills (optionally one zone) as one PDF, made on the server by Typst. The browser printout comes
 * in parts of 150 because a whole month was too much for a phone or an old computer to print; a PDF has no such
 * limit. The words are BillPrintout's, the same as the printout; resources/typst/bills.typ only lays them out.
 */
final class BillsPdf
{
    public function __construct(private readonly BillingDocuments $documents) {}

    public function installed(): bool
    {
        return Typst::installed();
    }

    /**
     * What Typst is given: every bill's printed words, in delivery order.
     *
     * @return array{title: string, month: string, bills: list<array<string, mixed>>}
     */
    public function data(CarbonInterface $month, ?string $zone): array
    {
        $bills = [];
        foreach ($this->documents->eachBillForMonth($month, $zone) as $document) {
            $bills[] = BillPrintout::of($document);
        }

        return [
            'title' => 'Water bills · '.$month->format('F Y').($zone !== null ? ' · '.$zone : ''),
            'month' => $month->format('F Y'),
            // Every bill of the month in one document (no parts), in the walking order they are delivered in.
            'bills' => $bills,
        ];
    }

    /** Make the PDF and return its path (a temporary file: the caller sends it and deletes it). */
    public function make(CarbonInterface $month, ?string $zone = null): string
    {
        return Typst::pdf('bills.typ', $this->data($month, $zone));
    }
}
