<?php

namespace Tests\Feature;

use App\Providers\AppServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The client address behind the production proxies (D3): Vercel, then Fly.io. */
final class ClientAddressTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-origin-secret';

    private const WEB_HOST = '198.51.100.1';

    private const FIRST_VISITOR = '203.0.113.9';

    private const SECOND_VISITOR = '203.0.113.10';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.client_ip_header' => 'Fly-Client-IP', 'app.origin_secret' => self::SECRET]);
        Route::get('/api/client', fn (Request $request) => ['ip' => $request->ip()]);
    }

    protected function tearDown(): void
    {
        TrustProxies::flushState();
        parent::tearDown();
    }

    /** @param array<string, string> $headers */
    #[DataProvider('requests')]
    public function test_the_client_address_is_resolved_from_what_a_client_cannot_forge(array $headers, string $expected): void
    {
        $this->getJson('/api/client', $headers)->assertOk()->assertExactJson(['ip' => $expected]);
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function requests(): iterable
    {
        $direct = ['Fly-Client-IP' => '192.0.2.50'];
        $proxied = ['Fly-Client-IP' => self::WEB_HOST, 'X-Real-IP' => self::FIRST_VISITOR, 'X-Origin-Secret' => self::SECRET];

        yield 'through the web host' => [$proxied, self::FIRST_VISITOR];
        yield 'through the web host over IPv6' => [[...$proxied, 'X-Real-IP' => '2001:db8::1'], '2001:db8::1'];
        yield 'direct with a forged X-Forwarded-For' => [[...$direct, 'X-Forwarded-For' => self::FIRST_VISITOR], '192.0.2.50'];
        yield 'direct with a forged X-Real-IP' => [[...$direct, 'X-Real-IP' => self::FIRST_VISITOR], '192.0.2.50'];
        yield 'direct with a wrong secret' => [[...$direct, 'X-Real-IP' => self::FIRST_VISITOR, 'X-Origin-Secret' => 'guess'], '192.0.2.50'];
        yield 'web host with a forged X-Forwarded-For' => [[...$proxied, 'X-Forwarded-For' => '192.0.2.200'], self::FIRST_VISITOR];
        yield 'web host without a usable visitor address' => [[...$proxied, 'X-Real-IP' => 'unknown'], self::WEB_HOST];
        yield 'nothing from the platform' => [['X-Forwarded-For' => self::FIRST_VISITOR], '127.0.0.1'];
    }

    public function test_an_unset_secret_never_matches(): void
    {
        config(['app.origin_secret' => null]);

        $this->getJson('/api/client', ['Fly-Client-IP' => self::WEB_HOST, 'X-Real-IP' => self::FIRST_VISITOR, 'X-Origin-Secret' => ''])
            ->assertExactJson(['ip' => self::WEB_HOST]);
    }

    public function test_trusting_proxies_does_not_let_a_forwarded_header_replace_the_address(): void
    {
        config(['app.trusted_proxies' => '*']);
        (new AppServiceProvider($this->app))->boot();

        $this->getJson('/api/client', ['Fly-Client-IP' => '192.0.2.50', 'X-Forwarded-For' => self::FIRST_VISITOR])
            ->assertExactJson(['ip' => '192.0.2.50']);
    }

    public function test_without_a_platform_header_the_connection_address_is_kept(): void
    {
        config(['app.client_ip_header' => null]);

        $this->getJson('/api/client', ['Fly-Client-IP' => self::FIRST_VISITOR, 'X-Real-IP' => self::FIRST_VISITOR, 'X-Origin-Secret' => self::SECRET])
            ->assertExactJson(['ip' => '127.0.0.1']);
    }

    public function test_two_visitors_behind_the_same_web_host_have_separate_api_limits(): void
    {
        $this->freezeTime();

        $this->assertSame('119', $this->remaining($this->proxiedFor(self::FIRST_VISITOR)));
        $this->assertSame('118', $this->remaining($this->proxiedFor(self::FIRST_VISITOR)));
        $this->assertSame('119', $this->remaining($this->proxiedFor(self::SECOND_VISITOR)));
        $this->assertSame('117', $this->remaining([...$this->proxiedFor(self::FIRST_VISITOR), 'X-Forwarded-For' => '192.0.2.200']));
    }

    public function test_failed_logins_block_only_the_visitor_who_made_them(): void
    {
        $this->freezeTime();

        foreach (range(1, 5) as $_) {
            $this->failLogin($this->proxiedFor(self::FIRST_VISITOR))->assertUnauthorized();
        }

        $this->failLogin($this->proxiedFor(self::FIRST_VISITOR))->assertTooManyRequests();
        $this->failLogin([...$this->proxiedFor(self::FIRST_VISITOR), 'X-Forwarded-For' => '192.0.2.200'])->assertTooManyRequests();
        $this->failLogin($this->proxiedFor(self::SECOND_VISITOR))->assertUnauthorized();
    }

    /** @return array<string, string> */
    private function proxiedFor(string $visitor): array
    {
        return ['Fly-Client-IP' => self::WEB_HOST, 'X-Real-IP' => $visitor, 'X-Origin-Secret' => self::SECRET];
    }

    /** @param array<string, string> $headers */
    private function remaining(array $headers): ?string
    {
        return $this->getJson('/api/time-zones', $headers)->assertOk()->headers->get('X-RateLimit-Remaining');
    }

    /** @param array<string, string> $headers */
    private function failLogin(array $headers): TestResponse
    {
        return $this->postJson('/api/login', ['email' => 'nobody@example.test', 'password' => 'wrong passphrase'], $headers);
    }
}
