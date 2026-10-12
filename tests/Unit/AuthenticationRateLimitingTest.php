<?php

namespace Tests\Unit;

use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Laravel\Fortify\Fortify;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

final class AuthenticationRateLimitingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        self::assertSame('array', config('cache.default'));
        $this->freezeTime();
    }

    public function test_login_limits_the_normalized_account_across_spoofed_forwarded_ips(): void
    {
        foreach (range(1, 20) as $attempt) {
            $username = $attempt % 2 === 0 ? 'elodie@example.com' : 'ÉLODIE@EXAMPLE.COM';

            self::assertSame(204, $this->throttle('login', [
                Fortify::username() => $username,
            ], '198.51.100.'.$attempt)->getStatusCode());
        }

        $input = [Fortify::username() => 'ELODIE@EXAMPLE.COM'];
        $blocked = $this->throttle('login', $input, '198.51.100.21');

        self::assertSame(429, $blocked->getStatusCode());
        self::assertSame('20', $blocked->headers->get('X-RateLimit-Limit'));
        self::assertSame(204, $this->throttle('login', [
            Fortify::username() => 'other@example.com',
        ], '198.51.100.21')->getStatusCode());

        $this->travel(61)->seconds();

        self::assertSame(204, $this->throttle('login', $input, '198.51.100.21')->getStatusCode());
    }

    public function test_login_keeps_the_five_attempt_per_account_and_ip_limit(): void
    {
        $input = [Fortify::username() => 'target@example.com'];

        foreach (range(1, 5) as $attempt) {
            self::assertSame(204, $this->throttle('login', $input)->getStatusCode());
        }

        $blocked = $this->throttle('login', $input);

        self::assertSame(429, $blocked->getStatusCode());
        self::assertSame('5', $blocked->headers->get('X-RateLimit-Limit'));
        self::assertSame(204, $this->throttle('login', $input, '198.51.100.2')->getStatusCode());
        self::assertSame(204, $this->throttle('login', [
            Fortify::username() => 'other@example.com',
        ])->getStatusCode());
    }

    #[DataProvider('passkeyTargets')]
    public function test_passkeys_limit_each_target_across_spoofed_forwarded_ips(bool $withCredential): void
    {
        $input = $withCredential ? ['credential' => ['id' => 'credential-a']] : [];
        $session = $withCredential ? null : $this->inMemorySession();

        foreach (range(1, 20) as $attempt) {
            self::assertSame(204, $this->throttle('passkeys', $input, '198.51.100.'.$attempt, $session)->getStatusCode());
        }

        $blocked = $this->throttle('passkeys', $input, '198.51.100.21', $session);

        self::assertSame(429, $blocked->getStatusCode());
        self::assertSame('20', $blocked->headers->get('X-RateLimit-Limit'));
        self::assertSame(204, $this->throttle('passkeys',
            $withCredential ? ['credential' => ['id' => 'credential-b']] : [],
            '198.51.100.21',
        )->getStatusCode());

        $this->travel(61)->seconds();

        self::assertSame(204, $this->throttle('passkeys', $input, '198.51.100.21', $session)->getStatusCode());
    }

    #[DataProvider('passkeyTargets')]
    public function test_passkeys_keep_the_ten_attempt_per_target_and_ip_limit(bool $withCredential): void
    {
        $input = $withCredential ? ['credential' => ['id' => 'credential-a']] : [];
        $session = $withCredential ? null : $this->inMemorySession();

        foreach (range(1, 10) as $attempt) {
            self::assertSame(204, $this->throttle('passkeys', $input, session: $session)->getStatusCode());
        }

        $blocked = $this->throttle('passkeys', $input, session: $session);

        self::assertSame(429, $blocked->getStatusCode());
        self::assertSame('10', $blocked->headers->get('X-RateLimit-Limit'));
        self::assertSame(204, $this->throttle('passkeys', $input, '198.51.100.2', $session)->getStatusCode());
        self::assertSame(204, $this->throttle('passkeys',
            $withCredential ? ['credential' => ['id' => 'credential-b']] : [],
        )->getStatusCode());
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function passkeyTargets(): array
    {
        return [
            'credential with changing sessions' => [true],
            'session fallback without a credential' => [false],
        ];
    }

    public function test_login_account_and_ip_limits_use_distinct_buckets(): void
    {
        foreach (range(1, 5) as $attempt) {
            self::assertSame(204, $this->throttle('login', [
                Fortify::username() => 'target@example.com',
            ])->getStatusCode());
        }

        $input = [Fortify::username() => 'target@example.com|198.51.100.1'];

        foreach (range(1, 20) as $attempt) {
            self::assertSame(204, $this->throttle('login', $input, '203.0.113.'.$attempt)->getStatusCode());
        }

        self::assertSame(429, $this->throttle('login', $input, '203.0.113.21')->getStatusCode());
    }

    public function test_passkey_credentials_and_session_ids_use_distinct_buckets(): void
    {
        $session = $this->inMemorySession();
        $input = ['credential' => ['id' => $session->getId()]];

        foreach (range(1, 20) as $attempt) {
            self::assertSame(204, $this->throttle('passkeys', $input, '198.51.100.'.$attempt)->getStatusCode());
        }

        self::assertSame(429, $this->throttle('passkeys', $input, '198.51.100.21')->getStatusCode());

        foreach (range(1, 20) as $attempt) {
            self::assertSame(204, $this->throttle('passkeys', [], '198.51.100.'.$attempt, $session)->getStatusCode());
        }

        self::assertSame(429, $this->throttle('passkeys', [], '198.51.100.21', $session)->getStatusCode());
    }

    public function test_two_factor_keeps_the_five_attempt_per_login_id_limit(): void
    {
        $session = $this->inMemorySession();
        $session->put('login.id', 42);

        foreach (range(1, 5) as $attempt) {
            self::assertSame(204, $this->throttle('two-factor', [], '198.51.100.'.$attempt, $session)->getStatusCode());
        }

        $blocked = $this->throttle('two-factor', [], '198.51.100.6', $session);

        self::assertSame(429, $blocked->getStatusCode());
        self::assertSame('5', $blocked->headers->get('X-RateLimit-Limit'));

        $session->put('login.id', 43);

        self::assertSame(204, $this->throttle('two-factor', [], '198.51.100.6', $session)->getStatusCode());
    }

    private function inMemorySession(): Store
    {
        return new Store('authentication-rate-limiting', new ArraySessionHandler(120));
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function throttle(string $limiter, array $input, string $ip = '198.51.100.1', ?Store $session = null): Response
    {
        $request = Request::create('/authentication-rate-limiting', 'POST', $input, server: [
            'REMOTE_ADDR' => '192.0.2.254',
            'HTTP_X_FORWARDED_FOR' => $ip,
        ]);
        $request->setLaravelSession($session ?? $this->inMemorySession());

        $trustedProxies = Request::getTrustedProxies();
        /** @var int<0, 63> $trustedHeaders */
        $trustedHeaders = Request::getTrustedHeaderSet();

        // Model spoofable forwarded IPs without changing the application's proxy configuration.
        Request::setTrustedProxies(['192.0.2.254'], Request::HEADER_X_FORWARDED_FOR);

        try {
            self::assertSame($ip, $request->ip());

            return $this->app->make(ThrottleRequests::class)->handle(
                $request,
                fn () => new Response('', 204),
                $limiter,
            );
        } catch (ThrottleRequestsException $exception) {
            return new Response('', $exception->getStatusCode(), $exception->getHeaders());
        } finally {
            Request::setTrustedProxies($trustedProxies, $trustedHeaders);
        }
    }
}
