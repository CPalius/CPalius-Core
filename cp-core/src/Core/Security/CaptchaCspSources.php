<?php

declare(strict_types=1);

namespace App\Core\Security;

use App\Core\Security\Http\CspSourceProviderInterface;

/**
 * Lets the configured captcha load through the site's Content-Security-Policy. Every provider renders its challenge in
 * an iframe and talks to its own API; with frame-src 'self' the widget was silently blocked on every form.
 */
final class CaptchaCspSources implements CspSourceProviderInterface
{
    private const HOSTS = [
        CaptchaService::PROVIDER_TURNSTILE => ['https://challenges.cloudflare.com'],
        CaptchaService::PROVIDER_RECAPTCHA => ['https://www.google.com', 'https://www.gstatic.com', 'https://www.recaptcha.net'],
        CaptchaService::PROVIDER_HCAPTCHA => ['https://hcaptcha.com', 'https://*.hcaptcha.com'],
    ];

    public function __construct(private readonly CaptchaService $captcha)
    {
    }

    public function cspSources(): array
    {
        $hosts = self::HOSTS[$this->captcha->resolveReadyProvider()] ?? [];

        return $hosts === [] ? [] : ['script-src' => $hosts, 'frame-src' => $hosts, 'connect-src' => $hosts];
    }
}
