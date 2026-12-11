<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Core\Notification\NotificationInboxPresenter;
use App\Core\Notification\Repository\NotificationRepository;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The administrator's notifications: every one of them, read or not, with "mark read" and "mark all read".
 * The bell in the header shows the newest unread ones and links here for the rest.
 */
#[Route('/aacp/notifications', name: 'aacp_notifications_')]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
final class AACPNotificationController extends AbstractController
{
    private const CSRF = 'aacp_notifications';
    private const PER_PAGE = 25;

    public function __construct(
        private readonly NotificationRepository $notifications,
        private readonly NotificationInboxPresenter $presenter,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    #[IsGranted('system.aacp.access')]
    public function index(Request $request): Response
    {
        $user = $this->requireUser();
        $unreadOnly = $request->query->getString('filter') === 'unread';
        $total = $this->notifications->countForUser($user, $unreadOnly);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min($pages, max(1, $request->query->getInt('page', 1)));

        $rows = [];
        foreach ($this->notifications->findPageForUser($user, self::PER_PAGE, ($page - 1) * self::PER_PAGE, $unreadOnly) as $notification) {
            $rows[] = $this->presenter->toArray($notification) + ['created' => $notification->getCreatedAt()];
        }

        return $this->render('aacp/notifications/index.html.twig', [
            'rows' => $rows,
            'unreadOnly' => $unreadOnly,
            'unread' => $this->notifications->countUnread($user),
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
        ]);
    }

    #[Route('/{id}/read', name: 'read', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function read(int $id, Request $request): Response
    {
        $user = $this->requireUser();
        $this->assertToken($request);

        $notification = $this->notifications->find($id);
        if ($notification === null || $notification->getUser()->getId() !== $user->getId()) {
            throw $this->createNotFoundException();
        }

        $notification->markRead();
        $this->entityManager->flush();

        return $this->answer($request);
    }

    #[Route('/read-all', name: 'read_all', methods: ['POST'])]
    public function readAll(Request $request): Response
    {
        $user = $this->requireUser();
        $this->assertToken($request);

        $this->notifications->markAllRead($user);
        $this->entityManager->flush();

        return $this->answer($request);
    }

    private function answer(Request $request): Response
    {
        if ($request->isXmlHttpRequest()) {
            return new JsonResponse(['ok' => true]);
        }

        // Back to wherever the button was pressed (the bell is on every AACP page), only ever to this site.
        $back = (string) $request->headers->get('Referer', '');
        $host = $request->getSchemeAndHttpHost();

        return $this->redirect(str_starts_with($back, $host.'/') ? $back : $this->generateUrl('aacp_notifications_index'));
    }

    private function assertToken(Request $request): void
    {
        if (!$this->isCsrfTokenValid(self::CSRF, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
    }

    private function requireUser(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }
}
