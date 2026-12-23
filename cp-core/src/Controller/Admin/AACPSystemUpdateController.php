<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Core\Annotation\CpAdminMenu;
use App\Core\Security\Reauth\RequiresRecentAuth;
use App\Core\Extension\ExtensionCatalogue;
use App\Core\SystemUpdate\ChangelogReader;
use App\Core\SystemUpdate\DependencyInspector;
use App\Core\SystemUpdate\ExtensionUpdater;
use App\Core\SystemUpdate\SystemUpdater;
use App\Core\SystemUpdate\UpdateStore;
use App\Core\TextFormat\Filter\MarkdownFilter;
use App\Core\TextFormat\TextFilterContext;
use App\Core\Version\CpVersion;
use App\Core\Version\ReleaseChecker;
use App\Core\Version\UpdateNotifier;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * System update screen: one card to see where the installation stands, one button to move it forward.
 *
 * Starting an update answers the browser at once and carries on after the connection is closed; the page then
 * polls /status. The long work never runs inside a request the administrator is waiting on.
 */
#[Route('/aacp/system-update', name: 'aacp_sysupdate_')]
#[IsGranted('system.update.manage')]
final class AACPSystemUpdateController extends AbstractController
{
    private const CSRF = 'aacp_sysupdate';
    private const CHECK_MAX_AGE = 120;
    private const HISTORY_PER_PAGE = 5;
    private const NOTES_PER_PAGE = 6;

    public function __construct(
        private readonly SystemUpdater $updater,
        private readonly ExtensionUpdater $extensions,
        private readonly ReleaseChecker $releases,
        private readonly ChangelogReader $changelog,
        private readonly ExtensionCatalogue $catalogue,
        private readonly UpdateNotifier $notifier,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    #[CpAdminMenu(label: 'aacp.updates.menu', icon: 'heroicons:arrow-path', panel: 'aacp', priority: 25, capability: 'system.update.manage', parent: 'aacp_hub_system')]
    #[RequiresRecentAuth]
    public function index(Request $request): Response
    {
        $store = $this->updater->store();
        $running = $store->isRunning();
        $this->purgeLegacyFiles();

        if (!$running) {
            $this->releases->refreshIfStale(self::CHECK_MAX_AGE);
            $this->announce();
        }

        $history = $store->history();
        $pages = max(1, (int) ceil(\count($history) / self::HISTORY_PER_PAGE));
        $page = min($pages, max(1, $request->query->getInt('hpage', 1)));
        $drift = DependencyInspector::drift($store->projectDir());
        $installed = DependencyInspector::installedPackages($store->projectDir());
        $lastChanges = [];
        foreach ($history as $entry) {
            if (($entry['status'] ?? '') === 'success' && !empty($entry['dependencies'])) {
                $lastChanges = (array) $entry['dependencies'];
                break;
            }
        }

        $release = $this->releases->status();

        return $this->render('aacp/system_update/index.html.twig', [
            'version' => CpVersion::VERSION,
            'releasedAt' => CpVersion::RELEASED_AT,
            'release' => $release,
            'notes' => $release !== null && $release['outdated'] ? $this->renderNotes($release['version']) : null,
            'securityError' => $this->releases->securityError(),
            'channel' => $this->releases->channel(),
            'channelUrl' => $this->releases->channelUrl(),
            'channelKey' => $this->releases->channelPublicKey(),
            'blockers' => $this->updater->blockers(),
            'checks' => $this->updater->preflight(),
            'state' => $store->state(),
            'running' => $running,
            'pendingDatabase' => $running ? 0 : $this->updater->pendingDatabaseSteps(),
            'history' => \array_slice($history, ($page - 1) * self::HISTORY_PER_PAGE, self::HISTORY_PER_PAGE),
            'historyPage' => $page,
            'historyPages' => $pages,
            'drift' => $drift,
            'libraryCount' => \count($installed),
            'libraries' => $installed,
            'libraryChanges' => $lastChanges,
            'noteVersions' => array_keys($this->changelog->all()),
            'token' => $this->csrf->getToken(self::CSRF)->getValue(),
        ]);
    }

    #[Route('/check', name: 'check', methods: ['POST'])]
    public function check(Request $request): Response
    {
        $this->assertToken($request);

        $line = $this->releases->refresh();
        $this->announce();
        $failed = str_starts_with($line, 'Release check failed');
        $status = $this->releases->status();

        $this->addFlash($failed ? 'error' : 'success', $failed
            ? $this->translator->trans('aacp.version.check.failed', ['reason' => $line])
            : ($status !== null && $status['outdated']
                ? $this->translator->trans('aacp.version.check.found', ['version' => $status['version']])
                : $this->translator->trans('aacp.version.check.current', ['version' => CpVersion::VERSION])));

        return $this->redirectToRoute('aacp_sysupdate_index');
    }

    #[Route('/channel', name: 'channel', methods: ['POST'])]
    #[RequiresRecentAuth]
    public function channel(Request $request): Response
    {
        $this->assertToken($request);

        $name = (string) $request->request->get('channel', '');
        $saved = $this->releases->changeChannel(
            $name,
            (string) $request->request->get('channel_url', ''),
            (string) $request->request->get('channel_key', ''),
        );

        if (!$saved) {
            $this->addFlash('error', $this->translator->trans('aacp.version.channel.invalid'));

            return $this->redirectToRoute('aacp_sysupdate_index');
        }

        if (trim($name) === '') {
            $this->addFlash('success', $this->translator->trans('aacp.version.channel.cleared'));
        } else {
            $this->catalogue->refresh();
            $this->addFlash('success', $this->translator->trans('aacp.version.channel.saved'));
        }

        return $this->redirectToRoute('aacp_sysupdate_index');
    }

    #[Route('/start', name: 'start', methods: ['POST'])]
    #[RequiresRecentAuth]
    public function start(Request $request): Response
    {
        return $this->detached($request, function (): void {
            $this->updater->begin();
        }, function (): void {
            $this->updater->execute();
        });
    }

    #[Route('/finish', name: 'finish', methods: ['POST'])]
    #[RequiresRecentAuth]
    public function finish(Request $request): Response
    {
        return $this->detached($request, function (): void {
            $state = $this->updater->store()->state();
            if ($state['status'] !== UpdateStore::STATUS_AWAITING_FINISH) {
                throw new \RuntimeException('Nothing is waiting to be finished.');
            }
        }, function (): void {
            $this->updater->finish();
        });
    }

    #[Route('/resume', name: 'resume', methods: ['POST'])]
    #[RequiresRecentAuth]
    public function resume(Request $request): Response
    {
        return $this->detached($request, function (): void {
            if ($this->updater->store()->state()['status'] !== UpdateStore::STATUS_INTERRUPTED) {
                throw new \RuntimeException('Nothing to continue.');
            }
        }, function (): void {
            $this->updater->resume();
        });
    }

    #[Route('/extensions', name: 'extensions', methods: ['POST'])]
    #[RequiresRecentAuth]
    public function extensionUpdates(Request $request): Response
    {
        $selected = array_values(array_filter(
            (array) $request->request->all('items'),
            static fn (mixed $v): bool => \is_string($v) && preg_match('/^(modules|themes):[A-Za-z][A-Za-z0-9_-]*$/', $v) === 1,
        ));

        return $this->detached($request, function () use ($selected): void {
            $this->extensions->begin($selected);
        }, function (): void {
            $this->extensions->execute();
        });
    }

    #[Route('/database', name: 'database', methods: ['POST'])]
    #[RequiresRecentAuth]
    public function database(Request $request): Response
    {
        return $this->detached($request, function (): void {
            if ($this->updater->store()->isRunning()) {
                throw new \RuntimeException('aacp.version.blocker.update_running');
            }
        }, function (): void {
            try {
                $this->updater->updateDatabase();
            } catch (\Throwable) {
                // Recorded in the state and history by the updater; the page shows it.
            }
        });
    }

    #[Route('/status', name: 'status', methods: ['GET'])]
    public function status(Request $request): JsonResponse
    {
        if ($request->hasSession() && $request->getSession()->isStarted()) {
            $request->getSession()->save();
        }

        $state = $this->updater->store()->state();

        return $this->json([
            'ok' => true,
            'status' => $state['status'],
            'phase' => $state['phase'],
            'progress' => $state['progress'],
            'message' => $state['message'],
            'error' => $state['error'],
            'log' => $state['log'],
            'version' => CpVersion::VERSION,
        ], 200, ['Cache-Control' => 'no-store']);
    }

    #[Route('/notes', name: 'notes', methods: ['GET'])]
    public function notes(Request $request): Response
    {
        $all = array_values($this->changelog->all());
        $pages = max(1, (int) ceil(\count($all) / self::NOTES_PER_PAGE));
        $page = min($pages, max(1, $request->query->getInt('page', 1)));

        return $this->render('aacp/system_update/notes.html.twig', [
            'version' => CpVersion::VERSION,
            'rows' => \array_slice($all, ($page - 1) * self::NOTES_PER_PAGE, self::NOTES_PER_PAGE),
            'page' => $page,
            'pages' => $pages,
        ]);
    }

    #[Route('/notes/{ver}', name: 'note', methods: ['GET'], requirements: ['ver' => '\d+\.\d+\.\d+(?:\.\d+)?'])]
    public function note(string $ver): Response
    {
        $all = $this->changelog->all();

        if (!isset($all[$ver])) {
            throw new NotFoundHttpException();
        }

        $keys = array_keys($all);
        $i = (int) array_search($ver, $keys, true);

        return $this->render('aacp/system_update/note.html.twig', [
            'version' => CpVersion::VERSION,
            'entry' => $all[$ver],
            'html' => (new MarkdownFilter())->process($all[$ver]['text'], new TextFilterContext('markdown', TextFilterContext::PHASE_OUTPUT)),
            'newer' => $keys[$i - 1] ?? null,
            'older' => $keys[$i + 1] ?? null,
        ]);
    }

    /**
     * Runs $guard in the request (its exception becomes a 409 the page can show), answers {"ok":true}, closes the
     * connection and then runs $work.
     */
    private function detached(Request $request, callable $guard, callable $work): Response
    {
        $this->assertToken($request);

        try {
            $guard();
        } catch (\Throwable $e) {
            $message = $e->getMessage();

            return new JsonResponse(['ok' => false, 'error' => str_starts_with($message, 'aacp.') || str_starts_with($message, 'sysupdate.') ? $this->translator->trans($message) : $message], 409);
        }

        if ($request->hasSession() && $request->getSession()->isStarted()) {
            $request->getSession()->save();
        }

        $response = new JsonResponse(['ok' => true]);
        $response->headers->set('Connection', 'close');
        $response->headers->set('Content-Length', (string) \strlen((string) $response->getContent()));
        $response->send();

        ignore_user_abort(true);
        $work();

        exit;
    }

    /**
     * Tells the administrators (bell) about a newer core, module or theme right away instead of at the next cron run.
     * One notification per item and version; asking again changes nothing.
     */
    /**
     * Sites moved up by the old updater have no installed.json, so a release
     * cannot know which files it dropped. These are the files of the retired
     * update screen; remove them once, whichever way the site got here.
     */
    private function purgeLegacyFiles(): void
    {
        $root = $this->updater->store()->projectDir().'/cp-core/';

        foreach ([
            'src/Controller/Admin/AACPUpdateController.php',
            'templates/aacp/updates/index.html.twig',
            'tests/Integration/AacpUpdateControllerTest.php',
        ] as $file) {
            if (is_file($root.$file)) {
                @unlink($root.$file);
            }
        }
        @rmdir($root.'templates/aacp/updates');
    }

    private function announce(): void
    {
        try {
            $this->catalogue->refreshIfStale();
            $this->notifier->announce();
        } catch (\Throwable) {
            // A notification is never worth an error page on the update screen.
        }
    }

    private function assertToken(Request $request): void
    {
        $token = (string) ($request->headers->get('X-CSRF-Token') ?? $request->request->get('_token', ''));

        if (!$this->csrf->isTokenValid(new CsrfToken(self::CSRF, $token))) {
            throw new BadRequestHttpException($this->translator->trans('aacp.common.error.invalid_csrf'));
        }
    }

    private function renderNotes(string $version): ?string
    {
        $markdown = $this->releases->fetchNotes($version, null);

        return $markdown === null ? null : (new MarkdownFilter())->process($markdown, new TextFilterContext('markdown', TextFilterContext::PHASE_OUTPUT));
    }
}
