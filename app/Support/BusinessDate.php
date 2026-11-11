<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Container\Container;

/**
 * The calendar day used for every "cannot be in the future" business rule
 * (readings, service dates, replacements, imports), in one configurable timezone.
 */
final class BusinessDate
{
    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now(self::timezone())->startOfDay();
    }

    /** The current moment on the business clock, for date/time inputs staff fill in. */
    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::now(self::timezone());
    }

    public static function isFuture(CarbonInterface $date): bool
    {
        return $date->toDateString() > self::today()->toDateString();
    }

    public static function timezone(): string
    {
        // Pure unit tests and standalone scripts have no configuration repository: use UTC.
        $container = Container::getInstance();
        if (! $container->bound('config')) {
            return 'UTC';
        }
        $config = $container->make('config');

        return (string) $config->get('app.business_timezone', $config->get('app.timezone', 'UTC'));
    }
}
