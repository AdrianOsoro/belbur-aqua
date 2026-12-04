<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\StatementLink;
use App\Models\StatementLinkView;
use App\Models\User;
use App\Sms\PhoneNumber;
use App\Support\ActivityLog;
use App\Support\BusinessDate;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Each customer's own statement link: /s/<token> opens their balance, bills and payments with no login
 * (StatementLinkController). Texts carry it through the {statement} placeholder while the setting is on
 * (config sms.statement_links.enabled, off by default).
 *
 * The token is 11 letters and digits (62^11, about 65 bits, from the system's secure random source): short,
 * because every character of a text costs, and still far too many to guess at the rate limit. Only its SHA-256 is
 * looked up; the token itself is kept encrypted (StatementLink) so the bill text can be rebuilt and staff can copy it.
 *
 * Owner's choice to confirm (conservative default, 4 Dec 2026): links do not expire; one stops working when staff
 * make a new one or turn it off, and when the customer's phone number changes (the old number's holder could open it).
 */
class StatementLinks
{
    public const TOKEN_LENGTH = 11;

    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';

    public static function enabled(): bool
    {
        return (bool) config('sms.statement_links.enabled', false);
    }

    /** The full link for a token: the configured short address (or the app's own) + /s/<token>. */
    public static function url(string $token): string
    {
        $base = trim((string) config('sms.statement_links.url', ''));

        return rtrim($base !== '' ? $base : (string) config('app.url'), '/').'/s/'.$token;
    }

    public function active(Customer $customer): ?StatementLink
    {
        return StatementLink::query()->where('customer_id', $customer->id)->whereNull('revoked_at')->first();
    }

    /**
     * The link to put in a text: the working one, or a new one made now. None when staff turned the customer's link
     * off: a text must not quietly bring back a link someone stopped on purpose.
     */
    public function urlForText(Customer $customer): ?string
    {
        $link = $this->active($customer);
        // The number as stored now, not as the caller's copy of the customer had it (a held text is rebuilt from
        // models loaded earlier).
        $phone = self::phoneKey(Customer::query()->whereKey($customer->id)->value('phone'));
        if ($link !== null && $link->phone !== $phone) {
            // The number changed without the model event (an import's mass update): stop the old link and make a new
            // one for the new number, as an ordinary edit does (the old number's holder may have the old link).
            $this->revokeActive($customer, 'phone_changed', null);
            $link = null;
        }
        if ($link === null) {
            $last = StatementLink::query()->where('customer_id', $customer->id)->latest('id')->first();
            if ($last?->revoked_reason === 'turned_off') {
                return null;
            }
            $link = $this->create($customer, null, $phone)[0];
        }

        return self::url($link->token);
    }

    /**
     * A new link for the customer; the working one, if any, stops working. Returns the link and its token.
     *
     * @return array{0: StatementLink, 1: string}
     */
    public function replace(Customer $customer, ?User $actor): array
    {
        return DB::transaction(function () use ($customer, $actor) {
            $replaced = $this->revokeActive($customer, 'replaced', $actor);
            $made = $this->create($customer, $actor);
            if ($actor !== null) {
                ActivityLog::record('statement_link', $customer, [], $replaced ? 'Made a new statement link; the old one no longer works' : 'Made a statement link');
            }

            return $made;
        });
    }

    /** Stop the customer's link; no new one is made, not even for a text, until staff make one. */
    public function turnOff(Customer $customer, User $actor): bool
    {
        $done = $this->revokeActive($customer, 'turned_off', $actor);
        if ($done) {
            ActivityLog::record('statement_link', $customer, [], 'Turned off the statement link');
        }

        return $done;
    }

    /**
     * A new phone number stops the customer's link: whoever has the old number may have it in a text (the next text
     * carries a new one). Only a different number, not a new way of writing the same one. (Mass updates made with the
     * query builder fire no model event and are not seen here.)
     */
    public function customerUpdated(Customer $customer): void
    {
        if ($customer->wasChanged('phone') && self::phoneKey($customer->getRawOriginal('phone')) !== self::phoneKey($customer->phone)) {
            $this->revokeActive($customer, 'phone_changed', null);
        }
    }

    /**
     * The working link with this token, or null for a token that is wrong, malformed or no longer works, including a
     * link made for a phone number the customer no longer has: however the number changed (an edit, or an import's
     * mass update that fires no model event), whoever has the old number must not keep the statement.
     */
    public function find(string $token): ?StatementLink
    {
        if (preg_match('/\A[A-Za-z0-9]{'.self::TOKEN_LENGTH.'}\z/', $token) !== 1) {
            return null;
        }
        $link = StatementLink::query()->with('customer')->where('token_hash', hash('sha256', $token))->whereNull('revoked_at')->first();

        return $link !== null && $link->customer !== null && self::phoneMatches($link, $link->customer) ? $link : null;
    }

    /**
     * A phone number as compared for links: the Kenyan number (PhoneNumber::kenyan), so "0712 345 678" and
     * "+254712345678" are one number; anything else by its digits; no phone is "".
     */
    public static function phoneKey(?string $phone): string
    {
        return PhoneNumber::kenyan((string) $phone) ?? (string) preg_replace('/\D+/', '', (string) $phone);
    }

    /** Whether the link was made for the customer's phone number as it is now. */
    public static function phoneMatches(StatementLink $link, Customer $customer): bool
    {
        return $link->phone === self::phoneKey($customer->phone);
    }

    /**
     * Record one opening: when, a keyed hash of the address, and what was opened. Not when a link preview or another
     * robot fetched it (WhatsApp, Facebook, Telegram and the like fetch every link sent in a chat): that is no customer
     * opening it.
     */
    public function recordView(StatementLink $link, ?string $ip, string $what, ?string $userAgent = null): void
    {
        if (self::isRobot($userAgent)) {
            return;
        }
        $now = BusinessDate::instant(now());
        StatementLinkView::query()->create(['statement_link_id' => $link->id, 'viewed_at' => $now, 'ip_hash' => self::ipHash($ip), 'what' => $what]);
        // A query update: not the activity log, and no read-modify-write race on the count.
        StatementLink::query()->whereKey($link->id)->update(['last_opened_at' => $now, 'opens' => DB::raw('opens + 1')]);
    }

    /**
     * A link preview or crawler, by its user agent: the common ones by name, the rest by "bot" as a word or before a
     * version ("bingbot/2.0"; not a phone named "Cubot"), "crawler", "spider" or "preview".
     */
    public static function isRobot(?string $userAgent): bool
    {
        return $userAgent !== null && preg_match('/WhatsApp|facebookexternalhit|facebot|Twitterbot|Slackbot|TelegramBot|Googlebot|Discordbot|LinkedInBot|SkypeUriPreview|\bbot\b|[a-z]bot\/|crawler|spider|preview/i', $userAgent) === 1;
    }

    /** Openings kept this long, for staff to see a link is used; older ones are deleted (statement-links:prune-views). */
    public const VIEWS_KEPT_MONTHS = 12;

    /** Delete openings older than VIEWS_KEPT_MONTHS. Returns how many. */
    public function pruneViews(): int
    {
        return StatementLinkView::query()->where('viewed_at', '<', BusinessDate::instant(now()->subMonths(self::VIEWS_KEPT_MONTHS)))->delete();
    }

    /** The same address gives the same hash (so repeat visits and many places show), but the address is not kept. */
    public static function ipHash(?string $ip): string
    {
        return hash_hmac('sha256', 'statement-link-ip|'.($ip ?? ''), (string) config('app.key'));
    }

    /**
     * @return array{0: StatementLink, 1: string}
     */
    private function create(Customer $customer, ?User $actor, ?string $phone = null): array
    {
        try {
            // A savepoint: two texts for one customer at once both found no link; the second insert fails on the
            // one-working-link index and uses the first's.
            return DB::transaction(function () use ($customer, $actor, $phone) {
                $token = self::token();
                $link = StatementLink::query()->create([
                    'customer_id' => $customer->id,
                    'token_hash' => hash('sha256', $token),
                    'token' => $token,
                    'created_by' => $actor?->id,
                    'phone' => $phone ?? self::phoneKey(Customer::query()->whereKey($customer->id)->value('phone')),
                    'created_at' => BusinessDate::instant(now()),
                ]);

                return [$link, $token];
            });
        } catch (UniqueConstraintViolationException $exception) {
            $link = $this->active($customer) ?? throw $exception;

            return [$link, $link->token];
        }
    }

    private function revokeActive(Customer $customer, string $reason, ?User $actor): bool
    {
        return StatementLink::query()->where('customer_id', $customer->id)->whereNull('revoked_at')
            ->update(['revoked_at' => BusinessDate::instant(now()), 'revoked_reason' => $reason, 'revoked_by' => $actor?->id]) > 0;
    }

    private static function token(): string
    {
        $token = '';
        for ($i = 0; $i < self::TOKEN_LENGTH; $i++) {
            $token .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $token;
    }
}
