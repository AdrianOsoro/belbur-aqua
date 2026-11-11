<?php

namespace App\Http\Controllers;

use App\Models\Bill;
use App\Models\Customer;
use App\Models\Payment;
use App\Queries\BillingDocuments;
use Illuminate\Contracts\View\View;

/** Print-ready bills, receipts and statements (browser print or "Save as PDF"). */
class PrintableDocumentController extends Controller
{
    public function __construct(private BillingDocuments $documents) {}

    public function bill(Bill $bill): View
    {
        return view('documents.bill', $this->documents->bill($bill));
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
