<?php

declare(strict_types=1);

namespace App\Providers;

use GuzzleHttp\Client;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Override;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    #[Override]
    public function register(): void
    {
        $httpOptions = [
            'timeout' => 30,
            'connect_timeout' => 10,
            'allow_redirects' => false,
            'http_errors' => true,
        ];

        $this->app->singleton('gfmodules.prs_client', static fn (): Client => new Client(Arr::whereNotNull([
            'base_uri' => config('gfmodules.prs.url'),
            'cert' => config('gfmodules.prs.client_cert'),
            'ssl_key' => config('gfmodules.prs.client_key'),
            'verify' => config('gfmodules.prs.client_verify', true),
        ]) + $httpOptions));

        $this->app->singleton('gfmodules.prs_oauth_client', static fn (): Client => new Client(Arr::whereNotNull([
            'base_uri' => config('gfmodules.prs.oauth_url'),
            'cert' => config('gfmodules.prs.client_cert'),
            'ssl_key' => config('gfmodules.prs.client_key'),
            'verify' => config('gfmodules.prs.client_verify', true),
        ]) + $httpOptions));

        $this->app->singleton('gfmodules.nvi_client', static fn (): Client => new Client(Arr::whereNotNull([
            'base_uri' => config('gfmodules.nvi.url'),
            'cert' => config('gfmodules.nvi.client_cert'),
            'ssl_key' => config('gfmodules.nvi.client_key'),
            'verify' => config('gfmodules.nvi.client_verify', true),
        ]) + $httpOptions));

        $this->app->singleton('gfmodules.nvi_oauth_client', static fn (): Client => new Client(Arr::whereNotNull([
            'base_uri' => config('gfmodules.nvi.oauth_url'),
            'cert' => config('gfmodules.nvi.client_cert'),
            'ssl_key' => config('gfmodules.nvi.client_key'),
            'verify' => config('gfmodules.nvi.client_verify', true),
        ]) + $httpOptions));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if (config('app.force_https')) {
            URL::forceScheme('https');
        }

        $this->bootAuth();
    }

    public function bootAuth(): void
    {
    }
}
