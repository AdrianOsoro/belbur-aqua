<?php

namespace App\Http\Controllers;

use App\Models\Bill;
use App\Models\Customer;
use App\Models\Payment;
use App\Queries\BillingDocuments;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/** Print-ready bills, receipts and statements (browser print or "Save as PDF"). */
class PrintableDocumentController extends Controller
{
    public function __construct(private BillingDocuments $documents) {}

    public function bill(Bill $bill): View
    {
        return view('documents.bill', $this->documents->bill($bill));
    }

    /** All of a month's bills (YYYY-MM), optionally one zone, one per printed page. */
    public function bills(Request $request, string $month): View
    {
        abort_unless(preg_match('/\A\d{4}-(0[1-9]|1[0-2])\z/', $month) === 1, 404);
        $period = CarbonImmutable::createFromFormat('!Y-m', $month);
        $zone = filled($request->query('zone')) ? (string) $request->query('zone') : null;

        return view('documents.bills', ['month' => $period, 'zone' => $zone, 'documents' => $this->documents->billsForMonth($period, $zone)]);
    }

    public function receipt(Payment $payment): View
    {
        return view('documents.receipt', $this->documents->receipt($payment));
    }

    public function statement(Customer $customer): View
    {
        return view('documents.statement', $this->documents->statement($customer));
    }
}
