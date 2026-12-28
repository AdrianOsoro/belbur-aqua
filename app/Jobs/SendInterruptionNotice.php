<?php

namespace App\Jobs;

use App\Models\Customer;
use App\Models\ServiceInterruption;
use App\Sms\CustomerNotifications;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Texts every active customer in the affected zones about an interruption (or that supply is back).
 * A service notice, so customers who opted out of announcements still get it. Safe to rerun: each
 * customer is texted once per interruption and stage.
 */
class SendInterruptionNotice implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public int $interruptionId, public string $stage) {}

    public function handle(CustomerNotifications $notify): void
    {
        $interruption = ServiceInterruption::query()->findOrFail($this->interruptionId);
        self::recipients($interruption->zones)
            ->orderBy('id')->chunkById(200, function ($customers) use ($notify, $interruption) {
                foreach ($customers as $customer) {
                    match ($this->stage) {
                        'restored' => $notify->supplyRestored($customer, $interruption),
                        'called_off' => $notify->interruptionCalledOff($customer, $interruption),
                        default => $notify->interruptionNotice($customer, $interruption),
                    };
                }
            });
        $interruption->forceFill([$this->stage === 'notice' ? 'notice_sent_at' : 'restored_sent_at' => now()])->save();
    }

    /**
     * Customers texted about an interruption: active customers with an active connection in the zones
     * (every zone when the list is empty, i.e. the whole network). Also counted on the confirmation.
     *
     * @param  list<string>  $zones
     * @return \Illuminate\Database\Eloquent\Builder<Customer>
     */
    public static function recipients(array $zones): \Illuminate\Database\Eloquent\Builder
    {
        return Customer::query()->where('status', 'ACTIVE')
            ->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('connections')->whereColumn('connections.customer_id', 'customers.id')
                ->where('connections.status', 'ACTIVE')
                ->when($zones !== [], fn (Builder $q) => $q->whereIn('connections.zone', $zones)));
    }
}
