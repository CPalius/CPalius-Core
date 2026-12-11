<?php

declare(strict_types=1);

namespace Modules\Messages\Controller\Admin;

use App\Core\Annotation\CpAdminMenu;
use App\Core\Settings\SettingsRegistry;
use App\Entity\Setting;
use App\Entity\User;
use App\Repository\SettingRepository;
use Doctrine\ORM\EntityManagerInterface;
use Modules\Messages\Entity\MessageCampaign;
use Modules\Messages\Service\MessagesBroadcastService;
use Modules\Messages\Service\MessagesConfig;
use Modules\Messages\Service\MessagesDeniedException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Studio: write one message to every member (or the newest ones), and switch the welcome message on.
 * The wording around both is a CPalius mail template, edited under AACP > Mail templates.
 */
#[Route('/admin/messages/broadcast', name: 'admin_messages_broadcast_')]
#[IsGranted('messages.settings.manage')]
final class MessagesBroadcastAdminController extends AbstractController
{
    private const CSRF = 'admin_messages_broadcast';

    public function __construct(
        private readonly MessagesBroadcastService $broadcasts,
        private readonly MessagesConfig $config,
        private readonly EntityManagerInterface $em,
        private readonly SettingRepository $settingRepository,
        private readonly SettingsRegistry $settingsRegistry,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    #[CpAdminMenu(label: 'messages.menu.broadcast', icon: 'heroicons:megaphone', panel: 'studio', priority: 720, capability: 'messages.settings.manage', parent: 'admin_forum_dashboard')]
    public function index(): Response
    {
        $campaigns = $this->em->getRepository(MessageCampaign::class)->findBy(['kind' => MessageCampaign::KIND_BROADCAST], ['id' => 'DESC'], 30);

        return $this->render('@MessagesModule/admin/broadcast/index.html.twig', [
            'campaigns' => $campaigns,
            'csrfToken' => self::CSRF,
            'welcomeEnabled' => $this->config->welcomeEnabled(),
            'welcomeSender' => $this->config->welcomeSenderId() > 0 ? $this->em->find(User::class, $this->config->welcomeSenderId()) : null,
            'welcomeCampaign' => $this->em->getRepository(MessageCampaign::class)->findOneBy(['kind' => MessageCampaign::KIND_WELCOME]),
            'windowDays' => MessagesBroadcastService::WELCOME_WINDOW_DAYS,
        ]);
    }

    #[Route('/gonder', name: 'send', methods: ['POST'])]
    public function send(Request $request): Response
    {
        $this->assertToken($request);
        $actor = $this->getUser();
        if (!$actor instanceof User) {
            throw $this->createAccessDeniedException();
        }

        try {
            $campaign = $this->broadcasts->create(
                $actor,
                (string) $request->request->get('subject', ''),
                (string) $request->request->get('body', ''),
                (string) $request->request->get('audience', MessageCampaign::AUDIENCE_ALL),
                $request->request->getInt('days', 7),
            );
            $this->addFlash('success', $this->translator->trans('messages.broadcast.flash.queued', ['count' => $campaign->getTotalCount()]));
        } catch (MessagesDeniedException $e) {
            $this->addFlash('error', $this->translator->trans($e->getMessage()));
        }

        return $this->redirectToRoute('admin_messages_broadcast_index');
    }

    #[Route('/{id}/iptal', name: 'cancel', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function cancel(Request $request, int $id): Response
    {
        $this->assertToken($request);
        $campaign = $this->em->find(MessageCampaign::class, $id);
        if ($campaign instanceof MessageCampaign) {
            $this->broadcasts->cancel($campaign);
            $this->addFlash('success', $this->translator->trans('messages.broadcast.flash.cancelled'));
        }

        return $this->redirectToRoute('admin_messages_broadcast_index');
    }

    /** Welcome on/off. When switched on, it is written from the account that switched it on. */
    #[Route('/hosgeldin', name: 'welcome', methods: ['POST'])]
    public function welcome(Request $request): Response
    {
        $this->assertToken($request);
        $actor = $this->getUser();
        if (!$actor instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $enabled = $request->request->getBoolean('welcome_enabled');
        $values = ['messages.welcome_enabled' => $enabled ? '1' : '0'];
        if ($enabled && $this->config->welcomeSenderId() === 0) {
            $values['messages.welcome_sender'] = (string) $actor->getId();
        }
        if ($request->request->getBoolean('welcome_sender_me')) {
            $values['messages.welcome_sender'] = (string) $actor->getId();
        }

        $existing = $this->settingRepository->findIndexedByKeys(array_keys($values));
        foreach ($values as $key => $value) {
            $setting = $existing[$key] ?? null;
            if (!$setting instanceof Setting) {
                $setting = new Setting($key, 'messages');
                $this->em->persist($setting);
            }
            $setting->setSettingValue($value);
        }
        $this->em->flush();
        $this->settingsRegistry->clearCache(...array_keys($values));
        $this->addFlash('success', $this->translator->trans('messages.broadcast.flash.welcome_saved'));

        return $this->redirectToRoute('admin_messages_broadcast_index');
    }

    private function assertToken(Request $request): void
    {
        if (!$this->isCsrfTokenValid(self::CSRF, (string) $request->request->get('_token'))) {
            throw new BadRequestHttpException($this->translator->trans('messages.error.invalid_csrf'));
        }
    }
}
