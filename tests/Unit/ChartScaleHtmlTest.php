<?php

use App\Support\ChartScale;

it('prints shillings in a chart with their masked twin, so the eye button hides them', function () {
    expect((string) ChartScale::html(184615.0, 'kes'))->toBe('<span data-money-value>KES 184,615</span><span data-money-mask="KES"></span>')
        ->and((string) ChartScale::html(20000.0, 'kes', tick: true))->toBe('<span data-money-value>20K</span><span data-money-alt aria-hidden="true">•••</span>')
        // Other units are not money: printed as they are.
        ->and((string) ChartScale::html(1234.0, 'm3'))->toBe('1,234.0 m³')
        ->and((string) ChartScale::html(null, 'kes'))->toBe('—');
});
