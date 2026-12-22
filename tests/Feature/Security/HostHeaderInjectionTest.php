<?php

/**
 * Temuan pentest 22 Des 2026: X-Forwarded-Host kiriman klien dipantulkan ke
 * URL aset (<script src>, header Link). Di produksi URL absolut harus selalu
 * dibangun dari APP_URL, apa pun host yang dikirim klien.
 */

use App\Providers\AppServiceProvider;
use Illuminate\Support\Facades\URL;

afterEach(function () {
    URL::forceRootUrl(null);
    URL::forceScheme(null);
});

function bootCanonicalUrlAs(string $environment): void
{
    config(['app.url' => 'https://finwa.web.id']);
    app()->detectEnvironment(fn () => $environment);
    app()->getProvider(AppServiceProvider::class)->forceCanonicalRootUrl();
}

it('tidak memantulkan host palsu di halaman login produksi', function () {
    bootCanonicalUrlAs('production');

    $response = $this->get('https://evil-pentest.example/login');

    $response->assertOk();
    expect($response->getContent())->not->toContain('evil-pentest.example')
        ->and((string) $response->headers->get('Link'))->not->toContain('evil-pentest.example');
});

it('membangun url, aset, dan route dari APP_URL di produksi', function () {
    bootCanonicalUrlAs('production');

    $this->get('http://evil-pentest.example/up');

    expect(url('/reset-password/abc'))->toBe('https://finwa.web.id/reset-password/abc')
        ->and(asset('build/assets/app.js'))->toBe('https://finwa.web.id/build/assets/app.js')
        ->and(route('login'))->toBe('https://finwa.web.id/login');
});

it('tidak memaksa root url di luar produksi', function () {
    bootCanonicalUrlAs('local');

    $this->get('http://finwa.test/up');

    expect(url('/login'))->toBe('http://finwa.test/login');
});
