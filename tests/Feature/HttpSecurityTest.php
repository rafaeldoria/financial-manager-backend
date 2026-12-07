<?php

namespace Tests\Feature;

use App\Modules\Identity\Models\User;
use App\Providers\AppServiceProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesFinancialData;
use Tests\Concerns\UsesBrowserSession;
use Tests\TestCase;

final class HttpSecurityTest extends TestCase
{
    use CreatesFinancialData, RefreshDatabase, UsesBrowserSession;

    protected function tearDown(): void
    {
        TrustProxies::flushState();
        parent::tearDown();
    }

    public function test_authenticated_api_requests_are_limited_per_user(): void
    {
        $this->signIn('first@example.test');
        // A small limit keeps the test fast, with a key of its own so earlier requests do not count.
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(3)->by('test:'.$request->user()?->getAuthIdentifier()));

        foreach (range(1, 3) as $_) {
            $this->getJson('/api/accounts')->assertOk();
        }
        $this->getJson('/api/accounts')->assertTooManyRequests()->assertHeader('Retry-After');

        $this->signIn('second@example.test');
        $this->getJson('/api/accounts')->assertOk();
    }

    public function test_the_default_api_limit_is_per_user_with_the_address_as_fallback(): void
    {
        $limiter = RateLimiter::limiter('api');
        $guest = Request::create('/api/health', server: ['REMOTE_ADDR' => '203.0.113.7']);

        $this->assertSame(120, $limiter($guest)->maxAttempts);
        $this->assertSame('203.0.113.7', $limiter($guest)->key);
        $this->assertNotSame($limiter($guest)->key, $limiter($guest->setUserResolver(fn () => (new User)->forceFill(['id' => 9])))->key);
    }

    public function test_forwarded_client_details_are_ignored_unless_proxies_are_trusted(): void
    {
        $this->clientRoute();

        $this->getJson('/api/client', $this->forwarded())->assertOk()->assertJson(['ip' => '127.0.0.1', 'secure' => false]);
    }

    public function test_forwarded_client_details_are_used_when_the_proxy_is_trusted(): void
    {
        config(['app.trusted_proxies' => '*']);
        (new AppServiceProvider($this->app))->boot();
        $this->clientRoute();

        $this->getJson('/api/client', $this->forwarded())->assertOk()->assertJson(['ip' => '203.0.113.9', 'secure' => true]);
    }

    #[DataProvider('sessionEnvironments')]
    public function test_the_session_cookie_is_https_only_in_production_unless_configured_otherwise(array $environment, string $expected): void
    {
        // A separate process reads the real configuration for another environment.
        $output = Process::path(base_path())->env(['SESSION_SECURE_COOKIE' => false, ...$environment])->run([PHP_BINARY, 'artisan', 'config:show', 'session.secure'])->throw()->output();

        $this->assertStringContainsString($expected, $output);
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function sessionEnvironments(): iterable
    {
        yield 'production' => [['APP_ENV' => 'production'], 'true'];
        yield 'local' => [['APP_ENV' => 'local'], 'false'];
        yield 'production with an explicit override' => [['APP_ENV' => 'production', 'SESSION_SECURE_COOKIE' => 'false'], 'false'];
    }

    private function clientRoute(): void
    {
        Route::get('/api/client', fn (Request $request) => ['ip' => $request->ip(), 'secure' => $request->isSecure()]);
    }

    /** @return array<string, string> */
    private function forwarded(): array
    {
        return ['X-Forwarded-For' => '203.0.113.9', 'X-Forwarded-Proto' => 'https'];
    }
}
