<?php

declare(strict_types=1);

namespace App\Core\Mail;

use App\Core\Settings\SettingSecretCodec;
use App\Core\Settings\SettingsRegistry;
use App\Entity\Setting;
use App\Repository\SettingRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * "Connect with Google / Yandex" for outbound mail: the operator approves the account once, we keep its refresh token
 * and send over the provider's SMTP with XOAUTH2. No app password. The OAuth client (id + secret) is the site's own,
 * entered in AACP → Email; the redirect URI shown there must be registered with the provider.
 *
 * The refresh token and the connected address are plain cp_settings rows without a CpSetting definition, so they
 * never render as form fields and are only written here.
 */
final class MailOAuth
{
    public const PROVIDERS = [
        'google' => [
            'auth' => 'https://accounts.google.com/o/oauth2/v2/auth',
            'token' => 'https://oauth2.googleapis.com/token',
            // mail.google.com is the only Google scope that allows SMTP; openid+email returns the address in id_token.
            'scope' => 'https://mail.google.com/ openid email',
            'extra' => ['access_type' => 'offline', 'prompt' => 'consent'],
            'smtp' => 'smtp.gmail.com',
        ],
        'yandex' => [
            'auth' => 'https://oauth.yandex.com/authorize',
            'token' => 'https://oauth.yandex.com/token',
            'scope' => 'mail:smtp login:email',
            'extra' => ['force_confirm' => 'yes'],
            'smtp' => 'smtp.yandex.com',
        ],
    ];

    private const TOKEN_KEY = 'mail.oauth_refresh_token';
    private const EMAIL_KEY = 'mail.oauth_email';

    public function __construct(
        private readonly SettingsRegistry $settings,
        private readonly SettingRepository $settingRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly SettingSecretCodec $codec,
        private readonly HttpClientInterface $http,
    ) {
    }

    /** 'google', 'yandex' or '' when the site uses plain SMTP. */
    public function provider(): string
    {
        $p = (string) ($this->settings->get('mail.oauth_provider') ?? 'none');

        return isset(self::PROVIDERS[$p]) ? $p : '';
    }

    public function hasClient(): bool
    {
        return $this->provider() !== '' && $this->clientId() !== '' && $this->clientSecret() !== '';
    }

    /** The approved account, or '' when not connected (or connected under another provider). */
    public function email(): string
    {
        $stored = $this->stored();
        if ($stored === null || $stored['provider'] !== $this->provider()) {
            return '';
        }

        return $stored['email'];
    }

    public function isConnected(): bool
    {
        return $this->email() !== '';
    }

    public function smtpHost(): string
    {
        return self::PROVIDERS[$this->provider()]['smtp'] ?? '';
    }

    public function authorizationUrl(string $redirectUri, string $state): string
    {
        $p = self::PROVIDERS[$this->provider()] ?? throw new \RuntimeException('No OAuth provider selected.');

        return $p['auth'].'?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $this->clientId(),
            'redirect_uri' => $redirectUri,
            'scope' => $p['scope'],
            'state' => $state,
        ] + $p['extra']);
    }

    /** Exchanges the code from the consent screen and stores the refresh token. Returns the connected address. */
    public function connect(string $code, string $redirectUri): string
    {
        $token = $this->tokenRequest([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $redirectUri,
        ]);

        $refresh = (string) ($token['refresh_token'] ?? '');
        if ($refresh === '') {
            throw new \RuntimeException('The provider returned no refresh token.');
        }

        $email = $this->provider() === 'google'
            ? $this->emailFromIdToken((string) ($token['id_token'] ?? ''))
            : $this->yandexEmail((string) $token['access_token']);

        if (!filter_var($email, \FILTER_VALIDATE_EMAIL)) {
            throw new \RuntimeException('The provider did not return the account address.');
        }

        $this->write(self::TOKEN_KEY, $this->codec->seal($refresh));
        $this->write(self::EMAIL_KEY, $this->provider().':'.$email);

        return $email;
    }

    public function disconnect(): void
    {
        $this->write(self::TOKEN_KEY, '');
        $this->write(self::EMAIL_KEY, '');
    }

    /** A fresh access token for one SMTP session. ponytail: refreshed per send (~1 extra HTTPS call); cache it for bulk mail. */
    public function accessToken(): string
    {
        $stored = $this->stored() ?? throw new \RuntimeException('Mail account is not connected.');
        $token = $this->tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => $stored['refresh']]);

        return (string) ($token['access_token'] ?? throw new \RuntimeException('The provider returned no access token.'));
    }

    /** @return array<string, mixed> */
    private function tokenRequest(array $body): array
    {
        $response = $this->http->request('POST', self::PROVIDERS[$this->provider()]['token'], [
            'body' => $body + ['client_id' => $this->clientId(), 'client_secret' => $this->clientSecret()],
            'timeout' => 15,
        ]);
        $data = $response->toArray(false);

        if ($response->getStatusCode() !== 200 || isset($data['error'])) {
            throw new \RuntimeException('OAuth token request failed: '.($data['error_description'] ?? $data['error'] ?? $response->getStatusCode()));
        }

        return $data;
    }

    // The id_token comes straight from Google's token endpoint over TLS, so its payload is trusted without a signature check.
    private function emailFromIdToken(string $jwt): string
    {
        $payload = json_decode((string) base64_decode(strtr(explode('.', $jwt)[1] ?? '', '-_', '+/')), true);

        return \is_array($payload) ? (string) ($payload['email'] ?? '') : '';
    }

    private function yandexEmail(string $accessToken): string
    {
        $info = $this->http->request('GET', 'https://login.yandex.ru/info?format=json', [
            'headers' => ['Authorization' => 'OAuth '.$accessToken],
            'timeout' => 15,
        ])->toArray(false);

        return (string) ($info['default_email'] ?? '');
    }

    /** @return array{provider: string, email: string, refresh: string}|null */
    private function stored(): ?array
    {
        $rows = $this->settingRepository->findIndexedByKeys([self::TOKEN_KEY, self::EMAIL_KEY]);
        $refresh = $this->codec->reveal((string) ($rows[self::TOKEN_KEY] ?? null)?->getSettingValue());
        $parts = explode(':', (string) ($rows[self::EMAIL_KEY] ?? null)?->getSettingValue(), 2);

        if ($refresh === '' || \count($parts) !== 2) {
            return null;
        }

        return ['provider' => $parts[0], 'email' => $parts[1], 'refresh' => $refresh];
    }

    private function write(string $key, string $value): void
    {
        $setting = $this->settingRepository->findIndexedByKeys([$key])[$key] ?? null;
        if (!$setting instanceof Setting) {
            $setting = new Setting($key, 'core');
            $this->entityManager->persist($setting);
        }
        $setting->setSettingValue($value);
        $this->entityManager->flush();
    }

    private function clientId(): string
    {
        return trim((string) ($this->settings->get('mail.oauth_client_id') ?? ''));
    }

    private function clientSecret(): string
    {
        return trim((string) ($this->settings->get('mail.oauth_client_secret') ?? ''));
    }
}
