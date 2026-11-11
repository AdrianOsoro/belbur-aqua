<?php

namespace App\Sms;

use App\Models\Bill;
use App\Models\Customer;
use App\Models\Payment;
use App\Services\AccountService;
use App\Support\BusinessDate;
use App\Support\Decimal;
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
            $estimated = $bill->meterReading()->value('is_estimated') ? ' (ESTIMATED: meter not read)' : '';
            $body = $this->name().': '.$bill->billing_period->format('M Y').' water bill'.$estimated.' KES '.Decimal::format((string) $bill->total_charges)
                .' for '.Decimal::format((string) $bill->consumption, 2).' m3, due '.$bill->due_date->format('j M Y').'. '
                .$this->balanceLine($customer).$this->payLine($customer);
            $this->messenger->queue($customer, 'bill_issued', $body, 'bill:'.$bill->id);
        });
    }

    public function paymentReceived(Payment $payment): void
    {
        $this->safely('payment_received', function () use ($payment) {
            $customer = $payment->customer()->firstOrFail();
            $reference = $payment->transaction_reference ? ' (ref '.$payment->transaction_reference.')' : '';
            $body = $this->name().': payment of KES '.Decimal::format((string) $payment->amount).$reference.' received on '
                .$payment->paid_at->timezone(BusinessDate::timezone())->format('j M Y').'. Thank you. '.$this->balanceLine($customer);
            $this->messenger->queue($customer, 'payment_received', $body, 'payment:'.$payment->id);
        });
    }

    public function overdueReminder(Bill $bill, string $outstanding): void
    {
        $this->safely('overdue_reminder', function () use ($bill, $outstanding) {
            $customer = $bill->connection()->firstOrFail()->customer()->firstOrFail();
            $body = $this->name().': your '.$bill->billing_period->format('M Y').' water bill has KES '.Decimal::format($outstanding)
                .' unpaid, due '.$bill->due_date->format('j M Y').'. Please pay to avoid disconnection. '.$this->payLine($customer);
            $this->messenger->queue($customer, 'overdue_reminder', $body, 'bill:'.$bill->id);
        });
    }

    /** One warning per customer per month while they stay on the disconnection list. */
    public function disconnectionWarning(Customer $customer, string $overdue, string $since): void
    {
        $this->safely('disconnection_warning', function () use ($customer, $overdue, $since) {
            $contact = filled(config('billing.business.phone')) ? ' Call '.config('billing.business.phone').' to arrange payment.' : '';
            $body = $this->name().': account '.$customer->customer_number.' has KES '.Decimal::format($overdue).' overdue since '
                .$since.'. Your water supply may be disconnected unless this is paid.'.$contact.' '.$this->payLine($customer);
            $this->messenger->queue($customer, 'disconnection_warning', $body, 'customer:'.$customer->id.':'.BusinessDate::today()->format('Y-m'));
        });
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

    private function name(): string
    {
        return (string) config('billing.business.name', 'Belbur Aqua');
    }

    private function balanceLine(Customer $customer): string
    {
        $balance = $this->accounts->accountBalance($customer);

        return match (Decimal::compare($balance, '0')) {
            1 => 'Account balance KES '.Decimal::format($balance).'. ',
            -1 => 'Account in credit KES '.Decimal::format(ltrim($balance, '-')).'. ',
            default => 'Account fully paid. ',
        };
    }

    private function payLine(Customer $customer): string
    {
        $paybill = config('billing.business.mpesa_paybill');

        return filled($paybill) ? 'Pay via M-Pesa Paybill '.$paybill.', account '.$customer->customer_number.'.' : '';
    }
}
