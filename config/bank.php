<?php

// Bank statement reconciliation (Financial reports → Bank statement): the bank account's statement held against
// the cash deposits and bank payments recorded. Works with no settings.
return [
    'statement' => [
        'max_file_kb' => 5120,
        'max_rows' => 20000,
    ],

    // A deposit slip and the bank line that credits it: the bank's date may be a few days from the slip's (a
    // Friday deposit is often valued on Monday).
    'match_days' => 3,

    // Shown beside a deposit or payment the statement does not show, as worth a look: a line within this many
    // days with the same amount, or within match_days with an amount this many percent off (a short deposit).
    'near_miss_days' => 10,
    'near_miss_percent' => 10,

    // A credit is taken for the bank's interest (and kept out of "On the statement, not recorded") only when its
    // description starts with the bank's interest wording and it is under this many shillings. Anything larger
    // is listed as an ordinary credit for someone to account for.
    'interest_max' => 1000,
];
