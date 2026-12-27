<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Controller\Admin\AACPUserController;
use App\Tests\Support\IntegrationTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/** A borrowed session must not be able to move the address password resets go to. */
#[CoversNothing]
final class ProfileEmailChangeTest extends IntegrationTestCase
{
    public function testEmailChangeNeedsTheCurrentPassword(): void
    {
        $user = $this->authenticateAs('admin');
        $user->setPassword($this->container()->get(UserPasswordHasherInterface::class)->hashPassword($user, 'Right-Pass-1!'));
        $this->em()->flush();

        foreach (['' => 'admin@example.test', 'Right-Pass-1!' => 'new@example.test'] as $password => $expected) {
            $request = $this->pushRequest();
            $request->setMethod('POST');
            $request->request->set('profile', [
                '_token' => $this->container()->get(CsrfTokenManagerInterface::class)->getToken('aacp_profile_form')->getValue(),
                'email' => 'new@example.test',
                'username' => 'admin',
                'currentPassword' => $password,
            ]);

            $this->container()->get(AACPUserController::class)->profile($request);

            $this->em()->refresh($user);
            self::assertSame($expected, $user->getEmail());
        }
    }

    public function testAccountWithoutPanelAccessIsSentToItsOwnProfile(): void
    {
        $this->authenticateAs('member');
        $this->pushRequest();

        $response = $this->container()->get(AACPUserController::class)->profile($this->pushRequest());

        self::assertSame(302, $response->getStatusCode());
        self::assertStringContainsString('/hesap/profil', (string) $response->headers->get('Location'));
    }
}
