<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Providers\AppServiceProvider;
use App\Services\DemoService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ApplicationBootstrapTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->mock(DemoService::class);
        config(['app.key' => str_repeat('t', 32), 'app.debug' => false, 'app.locale' => 'nl']);
    }

    protected function tearDown(): void
    {
        Request::setTrustedHosts([]);

        parent::tearDown();
    }

    public function testHealthEndpointDoesNotRequireExternalServices(): void
    {
        $this->get('/up')->assertOk();
    }

    #[DataProvider('locales')]
    public function testLocaleUsesTheSessionOrConfiguredFallback(?string $locale, string $expectedLocale): void
    {
        $this->withSession(['locale' => $locale])
            ->post(route('locate', [], false))
            ->assertOk();

        self::assertSame($expectedLocale, $this->app->getLocale());
    }

    /** @return array<string, array{?string, string}> */
    public static function locales(): array
    {
        return [
            'Dutch' => ['nl', 'nl'],
            'English' => ['en', 'en'],
            'unsupported locale' => ['de', 'nl'],
            'no locale' => [null, 'nl'],
        ];
    }

    #[DataProvider('hosts')]
    public function testTrustedHostsMatchExactly(string $host, int $expectedStatus): void
    {
        $this->app->instance('env', 'production');
        config([
            'app.url' => 'http://unlisted.example.test',
            'app.trusted_hosts' => ['demo.example.test', 'other.example.test'],
        ]);

        $this->get('http://' . $host . '/up')->assertStatus($expectedStatus);
    }

    /** @return array<string, array{string, int}> */
    public static function hosts(): array
    {
        return [
            'allowed host' => ['demo.example.test', 200],
            'second allowed host' => ['other.example.test', 200],
            'unlisted host' => ['attacker.example.test', 400],
            'subdomain' => ['sub.demo.example.test', 400],
            'suffix' => ['demo.example.test.attacker.test', 400],
            'regex-like host' => ['demoXexampleXtest', 400],
            'unlisted application host' => ['unlisted.example.test', 400],
        ];
    }

    public function testWebPostsRequireACsrfToken(): void
    {
        $this->app->instance('env', 'production');
        config(['app.trusted_hosts' => ['localhost']]);

        $this->post('http://localhost/locate')->assertStatus(419);
    }

    public function testWebPostsAcceptTheSessionCsrfToken(): void
    {
        $this->app->instance('env', 'production');
        config(['app.trusted_hosts' => ['localhost']]);

        $this->withSession(['_token' => 'test-csrf-token'])
            ->post('http://localhost/locate', ['_token' => 'test-csrf-token'])
            ->assertOk();
    }

    #[DataProvider('httpsSettings')]
    public function testConfiguredHttpsIsAppliedToGeneratedUrls(bool $forceHttps, string $scheme): void
    {
        config(['app.force_https' => $forceHttps]);
        URL::forceRootUrl('http://demo.example.test');
        $this->app->getProvider(AppServiceProvider::class)->boot();

        self::assertSame($scheme . '://demo.example.test/step1', route('step_1'));
    }

    /** @return array<string, array{bool, string}> */
    public static function httpsSettings(): array
    {
        return [
            'HTTPS enabled' => [true, 'https'],
            'HTTPS disabled' => [false, 'http'],
        ];
    }
}
