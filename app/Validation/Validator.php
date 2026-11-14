<?php

namespace App\Validation;

use Illuminate\Validation\Validator as BaseValidator;

/** The framework's validator, with a stricter "date" rule for every form. */
class Validator extends BaseValidator
{
    /**
     * A date, with a four-figure year from 1900 on. One extra keystroke in a browser's year gives "20266-05-20",
     * which PHP reads as 20:26 o'clock on 6 May 2006: an adjustment, a go-live balance and a reading were saved
     * twenty years back with no warning.
     *
     * @param  string  $attribute
     * @param  mixed  $value
     */
    public function validateDate($attribute, $value): bool
    {
        if (! parent::validateDate($attribute, $value)) {
            return false;
        }
        if (! is_string($value)) {
            return true;
        }
        // (And two-figure month and day: "2026-011-14" was read as 11 January. A date as forms send it, with a time
        // at most: "20266/05/20" and "2026-05-20 +5 years" were read as other days.)
        if (preg_match('/^\d{4}-\d{2}-\d{2}([ T]\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?)?$/', trim($value)) !== 1) {
            return false;
        }
        $year = date_parse($value)['year'];

        return $year === false || ($year >= 1900 && $year <= 2999);
    }
}
