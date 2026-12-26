<?php

namespace App\Jobs;

use App\Models\Customer;
use App\Models\SmsCampaign;
use App\Models\User;
use App\Services\AccountService;
use App\Sms\MessageAudience;
use App\Sms\MessageTemplate;
use App\Sms\Messenger;
use App\Sms\PhoneNumber;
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
        // Phone and text already given to a customer of this announcement: a shared phone (a landlord on two
        // accounts) got the same text twice (24 Dec 2026: three such phones among 151 customers).
        $once = (bool) config('sms.announcements_once_per_phone', true);
        $given = [];
        // ... and the second phones that text is copied to once it has gone (Messenger::queueSecondPhone).
        $copied = [];
        Customer::query()->whereIn('id', $audience->query($campaign->audience, $campaign->audience_options ?? []))
            ->orderBy('id')->chunkById(200, function ($customers) use ($campaign, $messenger, $accounts, $author, $once, &$given, &$copied, &$sent): void {
                $balances = $accounts->accountBalances($customers->modelKeys());
                foreach ($customers as $customer) {
                    $body = MessageTemplate::render($campaign->body, $customer, $balances->get($customer->id));
                    if ($once && ($phone = PhoneNumber::kenyan($customer->phone)) !== null) {
                        // (Also on a rerun: the first account's text already exists, and the phone counts as given.)
                        $text = "\n".Messenger::plain($body);
                        $second = PhoneNumber::kenyan($customer->alt_phone);
                        // Left out only if their second phone gets it too: it is texted after the first, so leaving out
                        // a customer with a second phone of their own would leave that phone with nothing.
                        if (isset($given[$phone.$text]) && ($second === null || isset($given[$second.$text]) || isset($copied[$second.$text]))) {
                            continue;
                        }
                        $given[$phone.$text] = true;
                        $second !== null && $copied[$second.$text] = true;
                    }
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
