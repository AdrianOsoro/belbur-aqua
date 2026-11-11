<?php

namespace App\Sms;

use App\Models\Bill;
use App\Models\Customer;
use App\Models\Payment;
use App\Services\AccountService;
use App\Support\BusinessDate;
use App\Support\Decimal;
use App\Support\PaymentInstructions;
use Throwable;

/**
 * The automatic customer messages. A message failing to be recorded never blocks the bill or payment
 * it is about: the error is reported and the money record stands.
 */
final class CustomerNotifications
{
    public function __construct(private Messenger $messenger, private AccountService $accounts) {}

    public function billIssued(Bill $bill): void
    {
        $this->safely('bill_issued', function () use ($bill) {
            $customer = $bill->connection()->firstOrFail()->customer()->firstOrFail();
            $this->messenger->queue($customer, 'bill_issued', $this->billBody($bill), 'bill:'.$bill->id,
                hold: (bool) config('sms.bill_review', true));
        });
    }

    /** The bill text with today's figures (used again when a held text is sent, unless it was edited). */
    public function billBody(Bill $bill): string
    {
        $bill->loadMissing(['connection.customer', 'meterReading.meterInstallation.meter']);
        $customer = $bill->connection->customer;
        $paid = Decimal::normalize((string) $bill->paymentAllocations()->sum('amount'));
        $outstanding = Decimal::subtract((string) $bill->total_charges, $paid);
        $balance = $this->accounts->accountBalance($customer);
        $total = Decimal::compare($balance, '0') > 0 ? $balance : '0.00';
        $arrears = Decimal::subtract($total, Decimal::compare($outstanding, '0') > 0 ? $outstanding : '0.00');

        return $this->render('bill_issued', $customer, [
            '{month}' => $bill->billing_period->format('F Y'),
            '{estimated}' => $bill->meterReading?->is_estimated ? ' (ESTIMATED: meter not read)' : '',
            '{meter}' => (string) ($bill->meterReading?->meterInstallation?->meter->meter_number ?? ''),
            '{prev}' => Decimal::format((string) $bill->previous_reading, 2),
            '{curr}' => Decimal::format((string) $bill->current_reading, 2),
            '{used}' => Decimal::format((string) $bill->consumption, 2),
            '{charge}' => Decimal::format((string) $bill->consumption_charge),
            '{standing}' => Decimal::format((string) $bill->standing_fee),
            '{bill}' => Decimal::format((string) $bill->total_charges),
            '{arrears}' => Decimal::format(Decimal::compare($arrears, '0') > 0 ? $arrears : '0.00'),
            '{total}' => Decimal::format($total),
            '{due}' => $bill->due_date->format('j M Y'),
        ]);
    }

    public function paymentReceived(Payment $payment): void
    {
        $this->safely('payment_received', function () use ($payment) {
            $customer = $payment->customer()->firstOrFail();
            $body = $this->render('payment_received', $customer, [
                '{amount}' => Decimal::format((string) $payment->amount),
                '{ref}' => $payment->transaction_reference ?? $payment->payment_number,
                '{date}' => $payment->paid_at->timezone(BusinessDate::timezone())->format('j M Y'),
            ]);
            $this->messenger->queue($customer, 'payment_received', $body, 'payment:'.$payment->id);
        });
    }

    public function overdueReminder(Bill $bill, string $outstanding): void
    {
        $this->safely('overdue_reminder', function () use ($bill, $outstanding) {
            $customer = $bill->connection()->firstOrFail()->customer()->firstOrFail();
            $body = $this->render('overdue_reminder', $customer, [
                '{month}' => $bill->billing_period->format('F Y'),
                '{outstanding}' => Decimal::format($outstanding),
                '{due}' => $bill->due_date->format('j M Y'),
            ]);
            $this->messenger->queue($customer, 'overdue_reminder', $body, 'bill:'.$bill->id);
        });
    }

    /** One warning per customer per month while they stay on the disconnection list. */
    public function disconnectionWarning(Customer $customer, string $overdue, string $since): void
    {
        $this->safely('disconnection_warning', function () use ($customer, $overdue, $since) {
            $body = $this->render('disconnection_warning', $customer, ['{arrears}' => Decimal::format($overdue), '{since}' => $since]);
            $this->messenger->queue($customer, 'disconnection_warning', $body, 'customer:'.$customer->id.':'.BusinessDate::today()->format('Y-m'));
        });
    }

    /**
     * A message from its template in config/sms.php → templates. Every template can use {name},
     * {customer_number}, {balance}, {pay} and {phone} (the business contact number).
     *
     * @param  array<string, string>  $values
     */
    private function render(string $kind, Customer $customer, array $values): string
    {
        $balance = $this->accounts->accountBalance($customer);
        $text = strtr((string) config('sms.templates.'.$kind, ''), $values + [
            '{name}' => $customer->name,
            '{customer_number}' => (string) $customer->customer_number,
            '{balance}' => Decimal::format($balance),
            '{pay}' => PaymentInstructions::text($customer),
            '{phone}' => (string) config('billing.business.phone', ''),
        ]);

        // Tidy what an empty setting leaves behind, e.g. "Queries: ." when no phone is configured.
        return trim((string) preg_replace(['/ ?Queries: ?\.?$/m', '/Pay via M-Pesa:? ?(\n|$)/'], ['', '$1'], $text));
    }

    private function safely(string $kind, callable $send): void
    {
        if (! config('sms.send.'.$kind, true)) {
            return;
        }
        try {
            $send();
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
