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
        if (preg_match('/^\s*(\d+)-/', $value, $m) === 1 && strlen($m[1]) !== 4) {
            return false;
        }
        $year = date_parse($value)['year'];

        return $year === false || ($year >= 1900 && $year <= 2999);
    }
}
