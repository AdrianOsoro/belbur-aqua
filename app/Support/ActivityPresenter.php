<?php

namespace App\Support;

use App\Models\Payment;
use Carbon\CarbonImmutable;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Throwable;

/**
 * Activity log changes in plain words for office staff: field names and codes as labels, empty values
 * as a dash, and times in the business time zone (they are stored in UTC).
 */
final class ActivityPresenter
{
    /** Fields recorded by older entries that mean nothing to staff. */
    public const HIDDEN = ['email_verified_at', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at'];

    /** In a new record: an empty field, or another record's internal number, tells staff nothing. */
    public static function noise(string $field, mixed $value): bool
    {
        return $value === null || $value === '' || $value === []
            || (is_numeric($value) && preg_match('/(_id|\A(recorded|created|updated)_by)\z/', $field) === 1);
    }

    public static function field(string $field): string
    {
        if (isset(Settings::DEFINITIONS[$field])) {
            return Settings::DEFINITIONS[$field]['label'];
        }

        return Str::ucfirst(strtolower(Str::headline(str_replace('.', ' ', $field))));
    }

    /** The value for the page: amounts of money follow the eye button, like <x-ui.money>. */
    public static function html(string $field, mixed $value): HtmlString
    {
        $text = self::value($field, $value);
        if (preg_match('/(\A|_)(amount|balance|fee|charge|charges|total|price|cost|credit)\z/', $field) === 1 && is_numeric($text)) {
            return new HtmlString('<span data-money-value>'.e(Decimal::format($text)).'</span><span data-money-mask="KES"></span>');
        }

        return MaskedMoney::html($text);
    }

    public static function value(string $field, mixed $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }
        if (is_bool($value)) {
            return $value ? 'yes' : 'no';
        }
        if (is_array($value)) {
            return implode(', ', array_map(fn ($item) => is_scalar($item) ? (string) $item : (string) json_encode($item), $value)) ?: '—';
        }
        $text = is_scalar($value) ? (string) $value : (string) json_encode($value);

        if (in_array($field, ['paid_by', 'method', 'payment_method'], true)) {
            return Payment::methodLabel($text);
        }

        // Codes such as METER_AGENT or DISCONNECTED, only in fields that hold codes (never a meter or
        // customer number such as MTR004).
        if (preg_match('/(\A|_)(status|role|type|kind|category|purpose|method|reason|action)\z/', $field) === 1
            && preg_match('/\A[A-Z][A-Z0-9]*(_[A-Z0-9]+)*\z/', $text) === 1) {
            return Str::ucfirst(strtolower(str_replace('_', ' ', $text)));
        }
        // Moments (…_at) are stored in UTC: show them on the business clock.
        if (str_ends_with($field, '_at') && preg_match('/\A\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}/', $text) === 1) {
            try {
                return CarbonImmutable::parse($text, 'UTC')->setTimezone(BusinessDate::timezone())->format('j M Y H:i');
            } catch (Throwable) {
                return $text;
            }
        }
        // Calendar dates.
        if (preg_match('/\A\d{4}-\d{2}-\d{2}( 00:00:00)?\z/', $text) === 1) {
            return CarbonImmutable::parse(substr($text, 0, 10))->format('j M Y');
        }

        return $text;
    }
}
