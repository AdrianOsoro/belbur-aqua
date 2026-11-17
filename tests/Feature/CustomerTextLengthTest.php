<?php

use App\Sms\MessageTemplate;
use App\Sms\Messenger;

/*
 * Every customer text fits 2 SMS parts (owner, 15 Nov 2026). With ordinary figures the whole template fits;
 * with very long ones (a big debt, five-digit readings, a long account reference) it fits once the
 * "Queries" phone is dropped, which CustomerNotifications::render does first.
 */

function customerTextValues(bool $long): array
{
    return $long ? [
        '{name}' => 'Wanjiku-Muthoni', '{month}' => 'September 2026', '{estimated}' => ' (ESTIMATED)', '{meter}' => 'BA-21034567',
        '{prev}' => '12345.5', '{curr}' => '12399.25', '{used}' => '53.75', '{bill}' => '12,465.00', '{paid}' => ' (KES 1,000.00 paid)',
        '{balance}' => 'Arrears KES 24,930.00. TOTAL DUE KES 36,395.00', '{due}' => '16 Sep 2026',
        '{pay}' => 'Paybill 522533, Account 8104670#CUS00042', '{phone}' => '0712 345 678', '{amount}' => '12,465.00', '{ref}' => 'SKL4ABC12D',
        '{date}' => '15 Nov 2026', '{balance_text}' => 'You have KES 999,999.99 credit', '{outstanding}' => '12,465.00', '{arrears}' => '24,930.00', '{since}' => '16 Sep 2026', '{by}' => '23 Nov 2026',
        '{fee}' => '1,000.00', '{total}' => '24,930.00', '{count}' => '12', '{first_due}' => '30 Nov 2026', '{reason}' => 'gate locked, dog in compound',
        '{zones}' => 'Kahawa West, Githurai 45, Zimmerman', '{start}' => '16 Nov 08:00', '{until}' => ' to 17 Nov 18:00', '{cause}' => 'pipe repairs on the main line', '{usual}' => '18.5',
    ] : [
        '{name}' => 'Mary', '{month}' => 'November 2026', '{estimated}' => '', '{meter}' => '21034567', '{prev}' => '1234', '{curr}' => '1245',
        '{used}' => '11', '{bill}' => '1,465.00', '{paid}' => '', '{balance}' => 'TOTAL DUE KES 1,465.00', '{due}' => '1 Dec 2026',
        '{pay}' => 'Paybill 522533, Account 8104670#CUS0042', '{phone}' => '0712345678', '{amount}' => '1,465.00', '{ref}' => 'SKL4ABC12D',
        '{date}' => '15 Nov 2026', '{balance_text}' => 'You now owe KES 1,465.00', '{outstanding}' => '1,465.00', '{arrears}' => '2,930.00', '{since}' => '1 Oct 2026', '{by}' => '18 Nov 2026',
        '{fee}' => '1,000.00', '{total}' => '2,930.00', '{count}' => '3', '{first_due}' => '30 Nov 2026', '{reason}' => 'gate locked',
        '{zones}' => 'Kahawa West', '{start}' => '16 Nov 08:00', '{until}' => '', '{cause}' => 'pipe repairs', '{usual}' => '11',
    ];
}

it('fits every customer text in 2 SMS parts with ordinary figures, the Queries phone included', function () {
    foreach (config('sms.templates') as $kind => $template) {
        $text = Messenger::plain(strtr($template, customerTextValues(false)), false);
        expect(MessageTemplate::parts($text))->toBeLessThanOrEqual(2, $kind.' takes '.MessageTemplate::parts($text).' parts');
    }
});

it('fits every customer text in 2 SMS parts with very long figures once the Queries phone is dropped', function () {
    foreach (config('sms.templates') as $kind => $template) {
        $text = (string) preg_replace('/ ?Queries: ?[^\n]*$/m', '', strtr($template, customerTextValues(true)));
        expect(MessageTemplate::parts(Messenger::plain($text, false)))->toBeLessThanOrEqual(2, $kind.' takes '.MessageTemplate::parts($text).' parts');
    }
});
