<?php

namespace App\Support;

use Illuminate\Support\HtmlString;

/**
 * Text that already has amounts written into it ("KES 76,453.59 cash received is not recorded as banked"), made
 * to follow the eye button like <x-ui.money>: each "KES …" amount gets the same masked twin. The text is escaped
 * first, so only the amounts become markup.
 */
final class MaskedMoney
{
    public static function html(string $text): HtmlString
    {
        $escaped = e($text);

        return new HtmlString((string) preg_replace(
            '/KES -?\d{1,3}(?:,\d{3})*(?:\.\d{1,2})?/',
            '<span class="whitespace-nowrap tabular-nums"><span data-money-value>$0</span><span data-money-mask="KES"></span></span>',
            $escaped,
        ));
    }
}
