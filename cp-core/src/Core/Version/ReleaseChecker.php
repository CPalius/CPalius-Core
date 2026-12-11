<?php

declare(strict_types=1);

namespace App\Core\Version;

use App\Core\Settings\SettingsRegistry;
use App\Core\Version\Service\ReleaseSecurityException;
use App\Core\Version\Service\ReleaseVerifier;
use App\Core\Webhook\SsrfGuard;
use App\Entity\Setting;
use App\Repository\SettingRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

/**
 * Asks the CPalius/version repository what the current release is, and
 * remembers the answer.
 *
 * The split that matters: refresh() talks to the network, status() never does.
 * A version check is a nice-to-have; a page render is not. Fetching over HTTP
 * while rendering would put GitHub's availability on the critical path of every
 * request that draws a footer — one DNS timeout and the whole site stalls for
 * however long the connect timeout is. So the network call happens on cron, the
 * result is written to cp_settings, and request-time code reads that row.
 *
 * Stored in cp_settings rather than a table of its own, following the same
 * convention as UpdateHookLedger: one JSON blob under one key needs no
 * migration, which keeps the checker working on an installation that has not
 * applied one yet.
 */
final class ReleaseChecker
{
    private const KEY = 'update.core.latest_release';

    /** Last signature/expiry/rollback failure; empty once a check verifies again. */
    private const ERROR_KEY = 'update.core.verify_error';

    /** Optional private channel (a hard-to-guess name) this installation also follows. */
    public const CHANNEL_KEY = 'update.core.channel';

    /** The server that private channel lives on; empty means STORE. */
    public const CHANNEL_URL_KEY = 'update.channel.url';

    /** Ed25519 key (base64) that signs that channel; empty means the key built into the core. */
    public const CHANNEL_PUBLIC_KEY = 'update.channel.public_key';

    /**
     * The core has exactly one source: the project's GitHub releases. latest.json
     * and patches.json are assets of the newest release, the archive and the notes
     * are assets of their own tag. Core code is never taken from a channel server.
     */
    public const CORE_REPOSITORY = 'https://github.com/CPalius/CPalius-Core/';
    public const CORE_FEED = self::CORE_REPOSITORY.'releases/latest/download/';
    public const CORE_DOWNLOADS = self::CORE_REPOSITORY.'releases/download/';

    /** The public module and theme store, and the default home of private channels. */
    public const STORE = 'https://updateserver.comez.dev/CPalius/';

    /** @deprecated since 2.6.3, kept so modules installed before it still load; use STORE or CORE_DOWNLOADS. */
    public const FEED = self::STORE;

    private const SOURCE = self::CORE_FEED.'latest.json';

    /** Give up quickly — cron should not hang on an unreachable host. */
    private const TIMEOUT_SECONDS = 8;

    /** Refuse absurd payloads; the real file is well under a kilobyte. */
    private const MAX_BYTES = 65536;

    /** Release notes are prose, not a payload — cap them well below a megabyte. */
    private const MAX_NOTES_BYTES = 262144;

    /**
     * Per-request memo. false means "checked, nothing stored" — distinct from
     * null, which means "not looked at yet"; without that distinction a fresh
     * installation would query on every call that returns nothing.
     *
     * @var array<string, mixed>|false|null
     */
    private array|false|null $memo = null;

    public function __construct(
        private readonly SettingRepository $settings,
        private readonly EntityManagerInterface $entityManager,
        private readonly SettingsRegistry $settingsRegistry,
        private readonly ReleaseVerifier $verifier,
    ) {
    }

    public function runningVersion(): string
    {
        return CpVersion::VERSION;
    }

    /**
     * The last known release state, without touching the network.
     *
     * Returns null when no check has succeeded yet — callers must treat that as
     * "unknown", never as "up to date". Rendering "you are current" off a check
     * that never ran is worse than rendering nothing.
     *
     * @return array{version: string, released_at: ?string, critical: bool, notes_url: ?string, notes_raw: ?string, download_zip: ?string, download_sha256: ?string, checked_at: ?string, outdated: bool}|null
     */
    public function status(): ?array
    {
        // Read through SettingsRegistry::getRaw() and memoise here besides:
        // getRaw() serves this from the same batch-loaded, cache.app-cached
        // map every settings read on the page already shares, rather than
        // this class running its own SELECT against cp_settings on top of
        // it — which, alongside UpdateHookLedger and whatever else an admin
        // page checks, was enough separate single-row reads of that one
        // table to trip Law 6.1's ten-per-table guard on a busy dashboard.
        // getRaw() needs no registered SettingDefinition, so this key stays
        // internal bookkeeping rather than an operator-editable setting —
        // putting it in the settings UI to make the read work would still be
        // the tail wagging the dog.
        if ($this->memo !== null) {
            return $this->memo === false ? null : $this->memo;
        }

        $raw = $this->settingsRegistry->getRaw(self::KEY);

        if (!\is_string($raw) || trim($raw) === '') {
            $this->memo = false;

            return null;
        }

        $decoded = json_decode($raw, true);

        if (!\is_array($decoded) || !isset($decoded['version']) || !\is_string($decoded['version'])) {
            $this->memo = false;

            return null;
        }

        $latest = $decoded['version'];

        return $this->memo = [
            'version' => $latest,
            'released_at' => \is_string($decoded['released_at'] ?? null) ? $decoded['released_at'] : null,
            'critical' => (bool) ($decoded['critical'] ?? false),
            'notes_url' => \is_string($decoded['notes_url'] ?? null) ? $decoded['notes_url'] : null,
            'notes_raw' => \is_string($decoded['notes_raw'] ?? null) ? $decoded['notes_raw'] : null,
            'download_zip' => \is_string($decoded['download_zip'] ?? null) ? $decoded['download_zip'] : null,
            'download_sha256' => \is_string($decoded['download_sha256'] ?? null) ? $decoded['download_sha256'] : null,
            'patch' => \is_array($decoded['patch'] ?? null) ? $decoded['patch'] : null,
            'checked_at' => \is_string($decoded['checked_at'] ?? null) ? $decoded['checked_at'] : null,
            // Recomputed on read, not stored: the running version changes when
            // files are overwritten by an update, and that must flip "outdated"
            // to false immediately — without waiting for the next cron run to
            // clear a stale flag.
            'outdated' => version_compare($latest, CpVersion::VERSION, '>'),
        ];
    }

    public function isOutdated(): bool
    {
        return $this->status()['outdated'] ?? false;
    }

    /**
     * Refreshes only if the stored result is older than $maxAgeSeconds.
     *
     * The updates screen calls this so that opening it shows current
     * information without waiting for tomorrow's cron. The staleness window is
     * what stops a browser refresh — or an admin leaving the tab open with a
     * reloader — from turning into a request-per-render against GitHub.
     */
    public function refreshIfStale(int $maxAgeSeconds = 900): void
    {
        $checkedAt = $this->status()['checked_at'] ?? null;

        if ($checkedAt !== null) {
            $age = time() - (int) strtotime($checkedAt);

            if ($age >= 0 && $age < $maxAgeSeconds) {
                return;
            }
        }

        $this->refresh();
    }

    /**
     * Release notes for a version, as raw Markdown, or null when unavailable.
     *
     * Fetched rather than stored: notes are read on one admin screen, and
     * keeping every release's prose in a settings row would grow a column that
     * nothing else needs. Failure is silent — a missing note must not stop the
     * page that reports the version from rendering.
     */
    public function fetchNotes(string $version, ?string $locale = null): ?string
    {
        if (preg_match('/^\d+(\.\d+){1,3}$/', $version) !== 1) {
            return null;
        }

        foreach ($this->noteUrls($version, $locale) as $url) {
            $body = $this->fetchNoteBody($url);

            if ($body !== null) {
                return $body;
            }
        }

        return null;
    }

    /**
     * Candidate note URLs, most specific first.
     *
     * The repository convention is that `<version>.md` is English and the
     * default, with translations alongside it as `<version>-<locale>.md`. So a
     * Turkish panel asks for `1.1.1-tr.md` and falls back to `1.1.1.md` when
     * that release was never translated — which is the common case for an old
     * release, and must show English prose rather than nothing.
     *
     * A regional locale contributes two candidates ("tr_TR" → tr_TR, then tr),
     * because a translation is far more likely to be filed under the language
     * than under the region.
     *
     * @return list<string>
     */
    private function noteUrls(string $version, ?string $locale): array
    {
        $base = self::CORE_DOWNLOADS.'v'.$version.'/';
        $urls = [];

        foreach ($this->localeCandidates($locale) as $candidate) {
            $urls[] = $base.$version.'-'.$candidate.'.md';
        }

        // The default file is always the last resort and always English.
        $urls[] = $base.$version.'.md';

        return $urls;
    }

    /**
     * @return list<string>
     */
    private function localeCandidates(?string $locale): array
    {
        $locale = trim((string) $locale);

        // This value ends up in a URL. Anything that is not plainly a locale is
        // dropped rather than escaped: a locale is a short, well-shaped token,
        // and there is no legitimate input this rejects.
        if (preg_match('/^[a-z]{2,3}(_[A-Za-z0-9]{2,4})?$/', $locale) !== 1) {
            return [];
        }

        // English is the default file; asking for "1.1.1-en.md" first would mean
        // a pointless 404 on every English panel.
        if (str_starts_with($locale, 'en')) {
            return [];
        }

        $candidates = [$locale];

        if (str_contains($locale, '_')) {
            $candidates[] = substr($locale, 0, (int) strpos($locale, '_'));
        }

        return $candidates;
    }

    private function fetchNoteBody(string $url): ?string
    {
        try {
            $response = $this->client()->request('GET', $url);

            if ($response->getStatusCode() !== 200) {
                return null;
            }

            // The update server answers a missing file with 200 and an HTML
            // page rather than 404; that page must not render as release notes.
            $type = strtolower((string) ($response->getHeaders(false)['content-type'][0] ?? ''));
            if (str_contains($type, 'html')) {
                return null;
            }

            $body = $response->getContent(false);
        } catch (\Throwable) {
            return null;
        }

        return \strlen($body) > self::MAX_NOTES_BYTES ? null : $body;
    }

    /**
     * Fetches the pointer file and stores the result. Called from cron.
     *
     * Never throws: a failed check is not a failed cron run. Returns a short
     * line for the cron log.
     */
    public function refresh(): string
    {
        try {
            $payload = $this->fetch();
        } catch (ReleaseSecurityException $e) {
            // Kept apart from network blips: this one blocks the update button.
            $this->store(self::ERROR_KEY, $e->getMessage());

            return 'Release check failed, keeping last known state: signature check refused the manifest: '.$e->getMessage();
        } catch (\Throwable $e) {
            // The previous result is deliberately left in place. A network
            // blip must not erase a known-good "update available" notice.
            return 'Release check failed, keeping last known state: '.$e->getMessage();
        }

        $this->persist($payload);
        $this->store(self::ERROR_KEY, '');

        $latest = $payload['version'];

        return version_compare($latest, CpVersion::VERSION, '>')
            ? \sprintf('Update available: %s (running %s).', $latest, CpVersion::VERSION)
            : \sprintf('Up to date (%s).', CpVersion::VERSION);
    }

    private function client(): \Symfony\Contracts\HttpClient\HttpClientInterface
    {
        return HttpClient::create([
            'timeout' => self::TIMEOUT_SECONDS,
            'max_duration' => self::TIMEOUT_SECONDS,
            'headers' => [
                'User-Agent' => 'CPalius/'.CpVersion::VERSION.' (+https://www.cpalius.com)',
            ],
        ]);
    }

    /**
     * @return array{version: string, released_at: ?string, critical: bool, notes_url: ?string, notes_raw: ?string, download_zip: ?string, download_sha256: ?string}
     */
    private function fetch(): array
    {
        // One core line for every site: the core always comes from the stable feed. A private channel carries
        // modules and themes only (ExtensionCatalogue reads its own signed index), so a channel can never hold a
        // site on a core number the stable line does not know.
        return $this->fetchFeed(self::SOURCE);
    }

    /**
     * The private channel this installation follows, or an empty string for stable only.
     */
    public function channel(): string
    {
        $raw = strtolower(trim((string) ($this->settingsRegistry->getRaw(self::CHANNEL_KEY) ?? '')));

        return preg_match('/^[a-z0-9][a-z0-9-]{5,63}$/', $raw) === 1 ? $raw : '';
    }

    /**
     * The channel server this installation was pointed at, or an empty string for STORE.
     */
    public function channelUrl(): string
    {
        return self::normalizeChannelUrl((string) ($this->settingsRegistry->getRaw(self::CHANNEL_URL_KEY) ?? '')) ?? '';
    }

    public function channelPublicKey(): string
    {
        return self::normalizePublicKey((string) ($this->settingsRegistry->getRaw(self::CHANNEL_PUBLIC_KEY) ?? '')) ?? '';
    }

    /**
     * Switches the private channel (modules and themes only). An empty name clears all three values.
     *
     * Returns false, storing nothing, when any value is unusable: a silently dropped address would send the site
     * to a different server than the one the administrator typed.
     */
    public function changeChannel(string $channel, string $url = '', string $publicKey = ''): bool
    {
        $channel = strtolower(trim($channel));
        $url = trim($url);
        $publicKey = trim($publicKey);

        if ($channel === '') {
            $url = $publicKey = '';
        } else {
            $url = self::normalizeChannelUrl($url);
            $publicKey = self::normalizePublicKey($publicKey);

            if (preg_match('/^[a-z0-9][a-z0-9-]{5,63}$/', $channel) !== 1 || $url === null || $publicKey === null) {
                return false;
            }

            if ($url !== '') {
                try {
                    (new SsrfGuard())->assertSafeUrl($url);
                } catch (\InvalidArgumentException) {
                    return false;
                }
            }
        }

        // The core no longer depends on the channel, so the stored core release (and its anti-rollback memory) stays.
        $this->store(self::CHANNEL_KEY, $channel);
        $this->store(self::CHANNEL_URL_KEY, $url);
        $this->store(self::CHANNEL_PUBLIC_KEY, $publicKey);
        $this->store(self::ERROR_KEY, '');

        return true;
    }

    /**
     * Accepts "ali.de/CPalius" or a full https URL and returns it with a trailing slash; '' stays '' and
     * anything else (another scheme, credentials, query, "..") is null.
     */
    public static function normalizeChannelUrl(string $url): ?string
    {
        $url = trim($url);

        if ($url === '') {
            return '';
        }

        if (!str_contains($url, '://')) {
            $url = 'https://'.$url;
        }

        $url = rtrim($url, '/').'/';

        if (\strlen($url) > 200 || str_contains($url, '..')
            || preg_match('~^https://[A-Za-z0-9.-]+(:\d{1,5})?/([A-Za-z0-9._\~-]+/)*$~D', $url) !== 1) {
            return null;
        }

        return $url;
    }

    private static function normalizePublicKey(string $key): ?string
    {
        $key = trim($key);

        if ($key === '') {
            return '';
        }

        $raw = base64_decode($key, true);

        return $raw !== false && \strlen($raw) === 32 ? $key : null;
    }

    /**
     * @return array{version: string, released_at: ?string, critical: bool, notes_url: ?string, notes_raw: ?string, download_zip: ?string, download_sha256: ?string}
     */
    private function fetchFeed(string $url): array
    {
        try {
            $response = $this->client()->request('GET', $url);
            $status = $response->getStatusCode();

            if ($status !== 200) {
                throw new \RuntimeException('HTTP '.$status);
            }

            $body = $response->getContent(false);
        } catch (ExceptionInterface $e) {
            throw new \RuntimeException($e->getMessage(), 0, $e);
        }

        if (\strlen($body) > self::MAX_BYTES) {
            throw new \RuntimeException('Payload too large');
        }

        $decoded = json_decode($body, true);

        if (!\is_array($decoded)) {
            throw new \RuntimeException('Malformed JSON');
        }

        // Before any field is trusted: a forged or stale manifest stops here.
        $this->verifier->verify($decoded, CpVersion::VERSION, $this->status()['version'] ?? null);

        $version = $decoded['version'] ?? null;

        // A pointer whose version does not parse would sort wrong against the
        // running version and could announce a downgrade as an update. Reject
        // it rather than store it.
        if (!\is_string($version) || preg_match('/^\d+(\.\d+){1,3}$/', $version) !== 1) {
            throw new \RuntimeException('Unusable version value');
        }

        $notes = $decoded['notes'] ?? null;
        $notesUrl = \is_array($notes) && \is_string($notes['url'] ?? null) ? $notes['url'] : null;
        $notesRaw = \is_array($notes) && \is_string($notes['raw'] ?? null) ? $notes['raw'] : null;

        $download = $decoded['download'] ?? null;
        $zip = \is_array($download) && \is_string($download['zip'] ?? null) ? $download['zip'] : null;
        $sha = \is_array($download) && \is_string($download['sha256'] ?? null) ? $download['sha256'] : null;

        // Everything below is remote input that ends up either as a link in the
        // admin panel or as the source of code this installation will execute.
        // Anything that is not plainly ours is dropped rather than trusted.
        $notesUrl = $this->trustedUrl($notesUrl, [self::CORE_REPOSITORY]);
        $notesRaw = $this->trustedUrl($notesRaw, [self::CORE_REPOSITORY]);
        $zip = $this->trustedUrl($zip, [
            self::CORE_DOWNLOADS,
            'https://www.cpalius.com/',
            'https://cpalius.com/',
        ]);

        // A digest that is not 64 hex characters cannot be a SHA-256, and an
        // archive URL without a usable digest is refused by the updater rather
        // than installed on trust.
        if ($sha !== null && preg_match('/^[a-f0-9]{64}$/i', $sha) !== 1) {
            $sha = null;
        }

        $payload = [
            'version' => $version,
            'released_at' => \is_string($decoded['released_at'] ?? null) ? $decoded['released_at'] : null,
            'critical' => (bool) ($decoded['critical'] ?? false),
            'notes_url' => $notesUrl,
            'notes_raw' => $notesRaw,
            'download_zip' => $zip,
            'download_sha256' => $sha,
        ];

        $patch = $this->readPatch($decoded);

        return $patch === null ? $payload : $payload + ['patch' => $patch];
    }

    /**
     * The incremental patch, only when it carries its own valid signature, comes from our release downloads and
     * names a plain list of relative paths. Anything else is ignored and the full package is used.
     *
     * @param array<string, mixed> $decoded a manifest that already passed verification
     *
     * @return array{base: string, zip: string, sha256: string, removed: list<string>}|null
     */
    private function readPatch(array $decoded): ?array
    {
        $patch = $decoded['patch'] ?? null;

        if (!\is_array($patch) || !$this->verifier->patchIsValid($decoded)) {
            return null;
        }

        $zip = $this->trustedUrl(\is_string($patch['zip'] ?? null) ? $patch['zip'] : null, [self::CORE_DOWNLOADS]);
        $sha = \is_string($patch['sha256'] ?? null) ? $patch['sha256'] : '';
        $base = \is_string($patch['base'] ?? null) ? $patch['base'] : '';
        $removed = $patch['removed'] ?? [];

        if ($zip === null || preg_match('/^[a-f0-9]{64}$/i', $sha) !== 1 || preg_match('/^\d+(\.\d+){1,3}$/', $base) !== 1 || !\is_array($removed)) {
            return null;
        }

        foreach ($removed as $path) {
            if (!\is_string($path) || $path === '' || str_contains($path, '..') || str_starts_with($path, '/') || str_contains($path, '\\')) {
                return null;
            }
        }

        return ['base' => $base, 'zip' => $zip, 'sha256' => strtolower($sha), 'removed' => array_values($removed)];
    }

    /**
     * @param list<string> $allowedPrefixes
     */
    private function trustedUrl(?string $url, array $allowedPrefixes): ?string
    {
        if ($url === null) {
            return null;
        }

        foreach ($allowedPrefixes as $prefix) {
            if (str_starts_with($url, $prefix)) {
                return $url;
            }
        }

        return null;
    }

    /**
     * @param array{version: string, released_at: ?string, critical: bool, notes_url: ?string, notes_raw: ?string, download_zip: ?string, download_sha256: ?string} $payload
     */
    private function persist(array $payload): void
    {
        $payload['checked_at'] = (new \DateTimeImmutable())->format(\DATE_ATOM);

        $this->store(self::KEY, json_encode($payload, \JSON_THROW_ON_ERROR));
        $this->memo = null;
    }

    /**
     * Why the last fetched manifest was refused, or null when none was.
     */
    public function securityError(): ?string
    {
        $raw = $this->settingsRegistry->getRaw(self::ERROR_KEY);

        return \is_string($raw) && trim($raw) !== '' ? $raw : null;
    }

    private function store(string $key, string $value): void
    {
        $setting = $this->settings->findOneBy(['settingKey' => $key]);

        if (!$setting instanceof Setting) {
            $setting = new Setting($key);
            $this->entityManager->persist($setting);
        }

        $setting->setSettingValue($value);

        $this->entityManager->flush();

        // Otherwise getRaw() keeps serving the pre-refresh value for up to
        // SettingsRegistry::CACHE_TTL after cron just wrote a new one.
        $this->settingsRegistry->clearCache();

        // Invalidate the memo so a refresh() followed by status() in the same
        // request — which is exactly what the updates screen does — sees the
        // value it just wrote rather than the one it read on the way in.
        $this->memo = null;
    }
}
