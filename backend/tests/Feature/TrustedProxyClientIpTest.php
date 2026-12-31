<?php

namespace Tests\Feature;

use App\Http\Middleware\TrustProxies;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Which address counts as "the client" for login lockout and rate limits. Addresses are RFC 5737/3849 examples. */
class TrustedProxyClientIpTest extends TestCase
{
    use RefreshDatabase;

    private const EDGE_V4 = '173.245.48.10';
    private const EDGE_V6 = '2606:4700::10';

    public function test_trusted_list_has_both_cloudflare_families_and_never_trusts_everyone(): void
    {
        $ranges = TrustProxies::CLOUDFLARE_RANGES;
        $this->assertNotEmpty(array_filter($ranges, fn ($r) => str_contains($r, '.')), 'IPv4 list is empty');
        $this->assertNotEmpty(array_filter($ranges, fn ($r) => str_contains($r, ':')), 'IPv6 list is empty');

        $proxies = (new \ReflectionProperty(TrustProxies::class, 'proxies'))->getValue(new TrustProxies());
        $this->assertSame([...$ranges, ...TrustProxies::LOOPBACK_RANGES], $proxies);
        foreach ($proxies as $range) {
            [$address, $bits] = explode('/', $range);
            $this->assertNotFalse(filter_var($address, FILTER_VALIDATE_IP), $range);
            $this->assertGreaterThanOrEqual(8, (int) $bits, $range);
        }
    }

    /** @return array<string, array{string, string, string}> socket address, X-Forwarded-For, expected client */
    public static function connections(): array
    {
        return [
            'direct IPv4, header ignored' => ['203.0.113.7', '198.51.100.1', '203.0.113.7'],
            'direct IPv6, header ignored' => ['2001:db8::7', '198.51.100.1', '2001:db8::7'],
            'private network, header ignored' => ['172.18.0.1', '198.51.100.1', '172.18.0.1'],
            'Cloudflare IPv4' => [self::EDGE_V4, '203.0.113.9', '203.0.113.9'],
            'Cloudflare IPv6' => [self::EDGE_V6, '2001:db8::9', '2001:db8::9'],
            'Cloudflare appends after a client-sent value' => [self::EDGE_V4, '198.51.100.1, 203.0.113.9', '203.0.113.9'],
            'loopback proxy' => ['127.0.0.1', '203.0.113.9', '203.0.113.9'],
            'loopback proxy behind Cloudflare' => ['127.0.0.1', '203.0.113.9, ' . self::EDGE_V4, '203.0.113.9'],
            'loopback proxy, direct client-sent value' => ['127.0.0.1', '198.51.100.1, 203.0.113.7', '203.0.113.7'],
        ];
    }

    #[DataProvider('connections')]
    public function test_client_ip(string $socket, string $forwardedFor, string $expected): void
    {
        $request = Request::create('/', 'GET', server: ['REMOTE_ADDR' => $socket, 'HTTP_X_FORWARDED_FOR' => $forwardedFor]);

        $seen = (new TrustProxies())->handle($request, fn (Request $r) => $r->ip());

        $this->assertSame($expected, $seen);
    }

    public function test_login_lockout_counts_a_direct_connection_by_its_own_address(): void
    {
        foreach ([401, 401, 401, 401, 429] as $i => $status) {
            $this->failedLogin('203.0.113.7', '198.51.100.' . ($i + 1))->assertStatus($status);
        }
    }

    public function test_login_lockout_separates_real_clients_behind_cloudflare(): void
    {
        foreach ([401, 401, 401, 401, 429] as $status) {
            $this->failedLogin(self::EDGE_V4, '203.0.113.9')->assertStatus($status);
        }
        $this->failedLogin(self::EDGE_V4, '203.0.113.10')->assertStatus(401);
        $this->failedLogin(self::EDGE_V6, '203.0.113.9')->assertStatus(429);
    }

    public function test_rate_limit_counts_a_direct_connection_by_its_own_address(): void
    {
        $remaining = fn (string $forwardedFor) => (int) $this
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
            ->getJson('/api/v1/health', ['X-Forwarded-For' => $forwardedFor])
            ->headers->get('X-RateLimit-Remaining');

        $first = $remaining('198.51.100.1');
        $this->assertGreaterThan(0, $first);
        $this->assertSame($first - 1, $remaining('198.51.100.2'));
    }

    private function failedLogin(string $socket, string $forwardedFor): \Illuminate\Testing\TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $socket])->postJson(
            '/api/v1/auth/login',
            ['email' => 'nobody@example.com', 'password' => 'wrong-pass'],
            ['X-Forwarded-For' => $forwardedFor],
        );
    }
}
