<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A message template may only use the placeholders it can fill. A misspelt one ({balence}) is otherwise
 * left as typed and sent to every customer, so it is refused with the list of what is allowed.
 */
final class KnownPlaceholders implements ValidationRule
{
    /** @param  list<string>  $allowed  e.g. ['{name}', '{balance}'] */
    public function __construct(private array $allowed) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }
        preg_match_all('/\{[^{}\s]{1,40}\}/u', $value, $matches);
        $unknown = array_values(array_unique(array_diff($matches[0], $this->allowed)));
        if ($unknown !== []) {
            $fail((count($unknown) === 1 ? 'Unknown placeholder ' : 'Unknown placeholders ').implode(', ', $unknown)
                .'. Customers would receive it exactly as typed. You can use: '.implode(' ', $this->allowed).'.');
        }
    }
}
