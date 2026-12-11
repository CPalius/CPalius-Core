<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Core\Annotation\CpAdminMenu;
use App\Core\Extension\ExtensionCatalogue;
use App\Core\SystemUpdate\ExtensionUpdater;
use App\Core\SystemUpdate\UpdateStore;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Module and theme updates. Deliberately not part of the core update screen: the core is one thing with one
 * version, extensions are many. A notification names the extension and links here; the run itself uses the same
 * endpoints, lock and progress as the core (AACPSystemUpdateController).
 */
#[IsGranted('system.update.manage')]
final class AACPExtensionUpdatesController extends AbstractController
{
    public function __construct(
        private readonly ExtensionUpdater $extensions,
        private readonly ExtensionCatalogue $catalogue,
        private readonly UpdateStore $store,
        private readonly CsrfTokenManagerInterface $csrf,
    ) {
    }

    #[Route('/aacp/store/updates', name: 'aacp_extension_updates', methods: ['GET'])]
    public function index(): Response
    {
        $running = $this->store->isRunning();

        if (!$running) {
            $this->catalogue->refreshIfStale();
        }

        return $this->render('aacp/system_update/extensions.html.twig', [
            'extensionUpdates' => $running ? [] : $this->extensions->pending(),
            'state' => $this->store->state(),
            'running' => $running,
            'token' => $this->csrf->getToken('aacp_sysupdate')->getValue(),
        ]);
    }
}
