<?php

namespace App\Queries;

use App\Models\Bill;
use App\Models\SmsMessage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Bills with use far above the meter's usual, each with its possible-leak text waiting for an administrator
 * (CustomerNotifications::leakAlert prepares them). Newest first.
 */
final class PossibleLeaks
{
    /** @return Builder<SmsMessage> */
    public static function waiting(): Builder
    {
        return SmsMessage::query()->where('kind', 'leak_alert')->where('status', SmsMessage::HELD);
    }

    public function __construct(private readonly BillTextInbox $inbox) {}

    /**
     * @return LengthAwarePaginator<int, array{message: SmsMessage, bill: Bill|null, usual: float|null, photo: int|null}>
     */
    public function paginate(int $perPage = 20): LengthAwarePaginator
    {
        $page = self::waiting()->with('customer:id,name,customer_number,phone')->orderByDesc('id')->paginate($perPage);
        $bills = Bill::query()->with(['connection:id,connection_number,zone', 'meterReading:id,photo_path'])
            ->whereIn('id', $page->getCollection()->pluck('subject_id'))->get()->keyBy('id');

        return $page->through(function (SmsMessage $message) use ($bills): array {
            $bill = $bills->get($message->subject_id);

            return [
                'message' => $message, 'bill' => $bill,
                'usual' => $bill === null ? null : $this->inbox->usualUse($bill),
                'photo' => $bill?->meterReading?->photo_path !== null ? $bill->meter_reading_id : null,
            ];
        });
    }
}
