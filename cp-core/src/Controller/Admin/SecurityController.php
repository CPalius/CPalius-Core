<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class SecurityController extends AbstractController
{
    /**
     * There is one sign-in page, /hesap/giris, for members and staff alike. This path stays as the
     * form's POST target (the firewall answers it) and sends old bookmarks to that page.
     */
    #[Route('/login', name: 'admin_login', methods: ['GET', 'POST'])]
    public function login(Request $request): Response
    {
        return $this->redirectToRoute('account_login', $request->query->all());
    }

    /**
     * Empty body: logout is handled by the firewall before this route. Exists for URL generation.
     */
    #[Route('/logout', name: 'admin_logout', methods: ['GET'])]
    public function logout(): never
    {
        throw new \LogicException('This method should never be reached; logout is handled by the security firewall.');
    }
}
