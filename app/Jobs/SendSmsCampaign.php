<?php

namespace App\Jobs;

use App\Models\Customer;
use App\Models\SmsCampaign;
use App\Models\User;
use App\Services\AccountService;
use App\Sms\MessageAudience;
use App\Sms\MessageTemplate;
use App\Sms\Messenger;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Records one message per customer of an announcement; each is then sent by SendSms. Safe to rerun. */
class SendSmsCampaign implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public int $campaignId) {}

    public function handle(MessageAudience $audience, Messenger $messenger, AccountService $accounts): void
    {
        $campaign = SmsCampaign::query()->findOrFail($this->campaignId);
        if ($campaign->status === 'SENT') {
            return;
        }
        $campaign->update(['status' => 'SENDING']);
        $author = User::query()->find($campaign->created_by);
        $sent = 0;
        Customer::query()->whereIn('id', $audience->query($campaign->audience, $campaign->audience_options ?? []))
            ->orderBy('id')->chunkById(200, function ($customers) use ($campaign, $messenger, $accounts, $author, &$sent): void {
                $balances = $accounts->accountBalances($customers->modelKeys());
                foreach ($customers as $customer) {
                    $body = MessageTemplate::render($campaign->body, $customer, $balances->get($customer->id));
                    // The subject makes a rerun skip customers already messaged for this announcement.
                    $message = $messenger->queue($customer, 'announcement', $body, 'campaign:'.$campaign->id.':'.$customer->id, $author);
                    $message !== null && $message->status !== 'SKIPPED' && $sent++;
                }
            });
        $campaign->update(['status' => 'SENT', 'recipients' => $sent, 'finished_at' => now()]);
    }

    public function failed(?\Throwable $exception): void
    {
        SmsCampaign::query()->whereKey($this->campaignId)->update(['status' => 'FAILED']);
    }
}
