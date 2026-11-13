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
        // Anything in braces is checked, including near-misses that would otherwise slip through and be sent
        // as typed: {first name}, { name }, {{name}}, and an unclosed {balance or a stray }.
        preg_match_all('/\{[^{}]{0,40}\}/u', $value, $matches);
        $unknown = array_values(array_unique(array_diff($matches[0], $this->allowed)));
        $stripped = (string) preg_replace('/\{[^{}]{0,40}\}/u', '', $value);
        if (preg_match('/\{\{|\}\}/u', $value) === 1 || str_contains($stripped, '{') || str_contains($stripped, '}')) {
            $fail('A placeholder is not written correctly: use single braces with nothing inside but the name, for example '
                .($this->allowed[0] ?? '{name}').'. You can use: '.implode(' ', $this->allowed).'.');

            return;
        }
        if ($unknown !== []) {
            $fail((count($unknown) === 1 ? 'Unknown placeholder ' : 'Unknown placeholders ').implode(', ', $unknown)
                .'. Customers would receive it exactly as typed. You can use: '.implode(' ', $this->allowed).'.');
        }
    }
}
