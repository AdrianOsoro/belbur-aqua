<?php

// Only what differs from the framework's messages (the rest still comes from there).
return [
    // (The rule also refuses a year typed with a figure too many: "20266-05-20" was saved as a date in 2006.)
    'date' => 'Enter a real date for the :attribute, with a four-figure year.',

    // Names as the screens show them (refusals said "the balance as of field").
    'attributes' => [
        'balanceAsOf' => 'opening balance date',
        'planFirstDue' => 'first instalment date',
        'holdUntil' => 'hold-until date',
        'paidAt' => 'date received',
        'adjustmentDate' => 'adjustment date',
        'readingDate' => 'reading date',
        'depositDate' => 'deposit date',
        'date' => 'date',
    ],
];
