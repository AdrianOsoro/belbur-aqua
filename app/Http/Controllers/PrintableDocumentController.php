<?php

namespace App\Http\Controllers;

use App\Models\Bill;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\WorkOrder;
use App\Queries\BillingDocuments;
use App\Queries\MoneyFlow;
use App\Services\BillsPdf;
use App\Services\StatementsPdf;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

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
        // In parts of BillingDocuments::printPart() bills, each its own document (one zone at a time works too).
        $parts = max(1, (int) ceil($this->documents->countForMonth($period, $zone) / BillingDocuments::printPart()));
        $part = min($parts, max(1, (int) $request->query('part', '1')));

        return view('documents.bills', ['month' => $period, 'zone' => $zone, 'part' => $part, 'parts' => $parts,
            'documents' => $this->documents->billsForMonth($period, $zone, $parts > 1 ? $part : null)]);
    }

    /** All of a month's bills (YYYY-MM), optionally one zone, as one PDF made on the server (BillsPdf, Typst). */
    public function billsPdf(Request $request, string $month, BillsPdf $pdf): BinaryFileResponse
    {
        abort_unless(preg_match('/\A\d{4}-(0[1-9]|1[0-2])\z/', $month) === 1, 404);
        abort_unless($pdf->installed(), 404);
        $period = CarbonImmutable::createFromFormat('!Y-m', $month);
        $zone = filled($request->query('zone')) ? (string) $request->query('zone') : null;
        $name = 'water-bills-'.$month.($zone !== null ? '-'.Str::slug($zone) : '').'.pdf';

        return response()->download($pdf->make($period, $zone), $name, ['Content-Type' => 'application/pdf'])->deleteFileAfterSend();
    }

    /** Receipt paper sizes: A4 for the office printer, small for an 80 mm receipt printer. */
    public const RECEIPT_SIZES = ['a4', 'small'];

    /**
     * A payment receipt on A4 or on 80 mm receipt paper. The size switch on the page sets ?size=; the choice is
     * kept in a cookie, so the office's receipt printer gets its size each time without asking.
     */
    public function receipt(Request $request, Payment $payment): Response
    {
        $asked = $request->query('size');
        $size = in_array($asked, self::RECEIPT_SIZES, true) ? $asked : $request->cookie('receipt_size');
        $size = in_array($size, self::RECEIPT_SIZES, true) ? $size : 'a4';

        $response = response()->view($size === 'small' ? 'documents.receipt-small' : 'documents.receipt', $this->documents->receipt($payment) + ['size' => $size]);

        return in_array($asked, self::RECEIPT_SIZES, true) ? $response->withCookie(cookie()->forever('receipt_size', $size)) : $response;
    }

    /** Open jobs for the field, by zone (optionally one zone or type). */
    public function jobs(Request $request): View
    {
        $zone = filled($request->query('zone')) ? (string) $request->query('zone') : null;
        $type = filled($request->query('type')) ? (string) $request->query('type') : null;
        $orders = WorkOrder::query()->open()->with(['customer', 'connection'])
            ->when($zone, fn ($q) => $q->where('zone', $zone))->when($type, fn ($q) => $q->where('type', $type))
            ->leftJoin('zones', 'zones.name', '=', 'work_orders.zone')->select('work_orders.*')
            ->orderByRaw("CASE work_orders.priority WHEN 'URGENT' THEN 0 ELSE 1 END")
            ->orderByRaw('zones.sort_order NULLS LAST')->orderBy('work_orders.id')->get();

        return view('documents.jobs', ['orders' => $orders, 'zone' => $zone]);
    }

    /** The photo kept with a finished job. */
    public function jobPhoto(WorkOrder $order): StreamedResponse
    {
        $disk = Storage::disk('reading-photos');
        abort_unless($order->photo_path !== null && $disk->exists($order->photo_path), 404);

        return $disk->response($order->photo_path, $order->number().'.'.pathinfo($order->photo_path, PATHINFO_EXTENSION), ['Cache-Control' => 'private, max-age=3600', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** A month's money in and out (YYYY-MM), for the owners' meeting or the file. */
    public function moneyFlow(string $month, MoneyFlow $flow): View
    {
        abort_unless(preg_match('/\A\d{4}-(0[1-9]|1[0-2])\z/', $month) === 1, 404);

        return view('documents.money-flow', $flow->month(CarbonImmutable::createFromFormat('!Y-m', $month)));
    }

    public function statement(Customer $customer): View
    {
        return view('documents.statement', $this->documents->statement($customer));
    }

    /** One customer's statement as a PDF made on the server (StatementsPdf, Typst), to send by WhatsApp or email. */
    public function statementPdf(Customer $customer, StatementsPdf $pdf): BinaryFileResponse
    {
        abort_unless($pdf->installed(), 404);

        return response()->download($pdf->forCustomer($customer), 'statement-'.Str::slug((string) $customer->customer_number).'.pdf',
            ['Content-Type' => 'application/pdf'])->deleteFileAfterSend();
    }

    /** The statement of every customer billed in a month (YYYY-MM), optionally one zone, as one PDF. */
    public function statementsPdf(Request $request, string $month, StatementsPdf $pdf): BinaryFileResponse
    {
        abort_unless(preg_match('/\A\d{4}-(0[1-9]|1[0-2])\z/', $month) === 1, 404);
        abort_unless($pdf->installed(), 404);
        $period = CarbonImmutable::createFromFormat('!Y-m', $month);
        $zone = filled($request->query('zone')) ? (string) $request->query('zone') : null;

        return response()->download($pdf->forMonth($period, $zone), 'statements-'.$month.($zone !== null ? '-'.Str::slug($zone) : '').'.pdf',
            ['Content-Type' => 'application/pdf'])->deleteFileAfterSend();
    }
}
