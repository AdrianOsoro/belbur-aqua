<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Receipt numbers customers can read out on the phone: R- and a running number of at least five digits
 * (R-01042). They were PAY- and a 36-character UUID, which wrapped over two lines on the 80 mm receipt and
 * could not be quoted when querying a payment. The number comes from the receipt_number_seq sequence, so
 * two payments recorded at once never share one.
 */
final class ReceiptNumber
{
    public const SEQUENCE = 'receipt_number_seq';

    public static function next(): string
    {
        return self::format((int) DB::scalar("SELECT nextval('".self::SEQUENCE."')"));
    }

    public static function format(int $number): string
    {
        return 'R-'.str_pad((string) $number, 5, '0', STR_PAD_LEFT);
    }
}
