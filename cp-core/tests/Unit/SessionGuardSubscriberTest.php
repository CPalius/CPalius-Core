<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Core\Security\RoleConfigManager;
use App\Core\Security\Service\SecurityEventRecorder;
use App\Core\Security\Session\SessionGuardSubscriber;
use App\Core\Security\Session\SessionRegistry;
use App\Core\Settings\SettingsRegistry;
use App\Entity\User;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

#[CoversClass(SessionGuardSubscriber::class)]
final class SessionGuardSubscriberTest extends TestCase
{
    /**
     * A token left in storage is written back into the fresh session by the firewall's
     * ContextListener, so an expired or revoked session stayed signed in.
     */
    public function testEndedSessionAlsoDropsTheSecurityToken(): void
    {
        $user = new User('staff@example.test');
        $tokens = new TokenStorage();
        $tokens->setToken(new UsernamePasswordToken($user, 'main', ['ROLE_USER']));

        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($user);

        $connection = $this->createStub(Connection::class);
        $connection->method('fetchOne')->willReturn(1); // revoked

        $blank = static fn (string $class): object => (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        $guard = new SessionGuardSubscriber(
            $security,
            new SessionRegistry($connection),
            $blank(SettingsRegistry::class),
            $blank(SecurityEventRecorder::class),
            $blank(RoleConfigManager::class),
            $tokens,
        );

        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $request = Request::create('/aacp');
        $request->setSession($session);
        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);

        $guard->onKernelRequest($event);

        self::assertSame(302, $event->getResponse()?->getStatusCode());
        self::assertNull($tokens->getToken());
    }
}
