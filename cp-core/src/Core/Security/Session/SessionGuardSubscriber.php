<?php

declare(strict_types=1);

namespace App\Core\Security\Session;

use App\Core\Security\Entity\SystemTelemetryLog;
use App\Core\Security\Http\LoginTargetPath;
use App\Core\Security\RoleConfigManager;
use App\Core\Security\Service\SecurityEventRecorder;
use App\Core\Security\TwoFactor\TwoFactorService;
use App\Core\Settings\SettingsRegistry;
use App\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Http\Event\LogoutEvent;

/**
 * Idle/absolute timeout, browser binding, and remote revoke. All rules are opt-in via settings.
 */
final class SessionGuardSubscriber implements EventSubscriberInterface
{
    private const KEY_STARTED = '_cp_session_started_at';
    private const KEY_SEEN = '_cp_session_last_seen_at';
    private const KEY_FINGERPRINT = '_cp_session_fingerprint';
    private const KEY_IP = '_cp_session_ip';

    /** Registry writes are throttled so an active session is not one UPDATE per request. */
    private const TOUCH_INTERVAL = 60;

    /** @var list<string> */
    private const SKIP_PREFIXES = ['/_wdt', '/_profiler', '/assets/', '/build/', '/uploads/'];

    public function __construct(
        private readonly Security $security,
        private readonly SessionRegistry $registry,
        private readonly SettingsRegistry $settings,
        private readonly SecurityEventRecorder $recorder,
        private readonly RoleConfigManager $roleConfigManager,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // After the firewall (8) so the token exists, before the 2FA gate (6).
            KernelEvents::REQUEST => ['onKernelRequest', 7],
            LogoutEvent::class => 'onLogout',
        ];
    }

    /** Drops the registry row on sign-out so the session list matches what is still usable. */
    public function onLogout(LogoutEvent $event): void
    {
        try {
            $request = $event->getRequest();
            if ($request->hasSession() && $request->getSession()->isStarted()) {
                $this->registry->forget($request->getSession()->getId());
            }
        } catch (\Throwable) {
            // Stale rows are pruned by the maintenance task.
        }
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();

        try {
            if ($this->shouldSkip($request) || !$request->hasSession()) {
                return;
            }

            $user = $this->security->getUser();
            if (!$user instanceof User) {
                return;
            }

            $session = $request->getSession();
            if (!$session->isStarted()) {
                return;
            }

            $reason = $this->violation($session, $request, $user);
        } catch (\Throwable) {
            // Could not even read the session: nothing to judge, leave the request alone.
            return;
        }

        if ($reason !== null) {
            // Fail closed: the session is ended and the visitor sent to the login page BEFORE any bookkeeping.
            // A telemetry or registry failure used to abort terminate() inside the catch below and leave an
            // expired session signed in.
            $event->setResponse($this->expiredResponse($request, $reason));
            $this->terminate($session, $request, $user, $reason);

            return;
        }

        try {
            $this->stamp($session, $request, $user);
        } catch (\Throwable) {
            // Stamping is bookkeeping; it never blocks the request.
        }
    }

    private function violation(SessionInterface $session, Request $request, User $user): ?string
    {
        if ($this->registry->isRevoked($session->getId())) {
            return 'revoked';
        }

        $now = time();

        $idleLimit = $this->idleLimitFor($user);
        $lastSeen = $session->get(self::KEY_SEEN);
        if ($idleLimit > 0 && \is_int($lastSeen) && $now - $lastSeen > $idleLimit) {
            return 'idle_timeout';
        }

        $absoluteLimit = $this->hours('security.session_absolute_hours');
        $startedAt = $session->get(self::KEY_STARTED);
        if ($absoluteLimit > 0 && \is_int($startedAt) && $now - $startedAt > $absoluteLimit) {
            return 'absolute_timeout';
        }

        if ((bool) $this->settings->get('security.session_bind_user_agent', true)) {
            $stored = $session->get(self::KEY_FINGERPRINT);
            if (\is_string($stored) && !hash_equals($stored, $this->registry->fingerprint($request))) {
                return 'user_agent_changed';
            }
        }

        if ((bool) $this->settings->get('security.session_bind_ip', false)) {
            $storedIp = $session->get(self::KEY_IP);
            $currentIp = (string) ($request->getClientIp() ?: '');
            if (\is_string($storedIp) && $storedIp !== '' && $currentIp !== '' && $storedIp !== $currentIp) {
                return 'ip_changed';
            }
        }

        return null;
    }

    private function stamp(SessionInterface $session, Request $request, User $user): void
    {
        $now = time();

        if (!\is_int($session->get(self::KEY_STARTED))) {
            $session->set(self::KEY_STARTED, $now);
        }
        if (!\is_string($session->get(self::KEY_FINGERPRINT))) {
            $session->set(self::KEY_FINGERPRINT, $this->registry->fingerprint($request));
        }
        if (!\is_string($session->get(self::KEY_IP))) {
            $session->set(self::KEY_IP, (string) ($request->getClientIp() ?: ''));
        }

        $lastSeen = $session->get(self::KEY_SEEN);
        if (\is_int($lastSeen) && $now - $lastSeen < self::TOUCH_INTERVAL) {
            return;
        }

        $session->set(self::KEY_SEEN, $now);
        $this->registry->touch($user, $session->getId(), $request);
    }

    private function terminate(SessionInterface $session, Request $request, User $user, string $reason): void
    {
        $sessionId = $session->getId();

        // Invalidate first and unconditionally; everything after it is best effort.
        try {
            $session->invalidate();
        } catch (\Throwable) {
            $session->clear();
        }

        try {
            $this->registry->forget($sessionId);
        } catch (\Throwable) {
        }

        try {
            $this->recorder->record(
                SystemTelemetryLog::EVENT_SESSION_REVOKED,
                SystemTelemetryLog::SEVERITY_WARNING,
                35,
                ['reason' => $reason],
                $request,
                $user->getId(),
            );
        } catch (\Throwable) {
        }
    }

    private function shouldSkip(Request $request): bool
    {
        $path = $request->getPathInfo();

        foreach (self::SKIP_PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Panel accounts get the shorter of the two limits. An open /aacp tab in an
     * unattended office is worth more to an attacker than an open profile page,
     * so it should not be allowed to sit idle for as long.
     */
    private function idleLimitFor(User $user): int
    {
        $general = $this->minutes('security.session_idle_minutes');
        $admin = $this->minutes('security.session_admin_idle_minutes');

        if ($admin <= 0 || !$this->isPrivileged($user)) {
            return $general;
        }

        return $general > 0 ? min($general, $admin) : $admin;
    }

    private function isPrivileged(User $user): bool
    {
        try {
            $capabilities = $this->roleConfigManager->getCapabilitiesForRoles($user->getCpaliusRoles());
        } catch (\Throwable) {
            return true; // unknown role set: apply the stricter panel limit
        }

        return \in_array(TwoFactorService::PRIVILEGED_CAPABILITY, $capabilities, true)
            || \in_array('*', $capabilities, true);
    }

    /**
     * A poll following a 302 to /login is stored as the next login target and
     * floods telemetry. fetch() callers get 401 instead.
     */
    private function expiredResponse(Request $request, string $reason): Response
    {
        if (LoginTargetPath::isMachineRequest($request)) {
            return new JsonResponse(['error' => 'session_expired', 'reason' => $reason], Response::HTTP_UNAUTHORIZED);
        }

        return new RedirectResponse($this->loginPath($request).'?session_expired='.$reason);
    }

    /**
     * Send people back to the door they came in by: an operator bounced out of
     * /aacp onto the public member login has to work out for themselves where
     * the panel login lives.
     */
    private function loginPath(Request $request): string
    {
        $path = $request->getPathInfo();

        return str_starts_with($path, '/aacp') || str_starts_with($path, '/admin') ? '/login' : '/hesap/giris';
    }

    /** Safe defaults when settings cannot be read, so a settings failure never switches the limits off. */
    private const FALLBACK = [
        'security.session_idle_minutes' => 60,
        'security.session_admin_idle_minutes' => 20,
        'security.session_absolute_hours' => 24,
    ];

    private function minutes(string $key): int
    {
        return $this->setting($key) * 60;
    }

    private function hours(string $key): int
    {
        return $this->setting($key) * 3600;
    }

    private function setting(string $key): int
    {
        try {
            return max(0, (int) $this->settings->get($key, self::FALLBACK[$key] ?? 0));
        } catch (\Throwable) {
            return self::FALLBACK[$key] ?? 0;
        }
    }
}
