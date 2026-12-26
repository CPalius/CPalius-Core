<?php

declare(strict_types=1);

namespace Modules\Forum\Service;

use App\Core\Settings\SettingsRegistry;
use App\Entity\User;
use Doctrine\ORM\QueryBuilder;
use Modules\Forum\Entity\ForumSection;
use Modules\Forum\Entity\ForumTopic;
use Modules\Forum\Repository\ForumSectionRepository;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Which boards a reader may see content from. Every list, search and preview that shows topic titles or post text
 * must go through this; opening a topic applies the same three rules (view permission, capability, password).
 */
final class ForumVisibility implements ResetInterface
{
    /** @var array<string, list<int>> */
    private array $hidden = [];

    public function __construct(
        private readonly ForumSectionRepository $sections,
        private readonly ForumPermissionService $permissions,
        private readonly ForumAccessService $access,
        private readonly SettingsRegistry $settings,
        private readonly Security $security,
    ) {
    }

    public function canRead(ForumSection $section): bool
    {
        return !\in_array($section->getId(), $this->hiddenSectionIds(), true);
    }

    /** For actions that take a topic id (watch, vote, preview...): the board rules plus the topic's own state. */
    public function canReadTopic(ForumTopic $topic): bool
    {
        if (!$this->canRead($topic->getSection())) {
            return false;
        }
        if (!$topic->isDeleted() && !$topic->isModerated() && !$topic->isPrivate()) {
            return true;
        }
        if ($this->security->isGranted('forum.topic.moderate')) {
            return true;
        }
        $user = $this->security->getUser();

        return !$topic->isDeleted() && $user instanceof User && $topic->getFirstPoster()?->getId() === $user->getId();
    }

    /** A board's "last post" is aggregated from its sub-boards too, so one hidden descendant hides it. */
    public function canShowLastPost(ForumSection $board): bool
    {
        $hidden = $this->hiddenSectionIds();
        if ($hidden === []) {
            return true;
        }

        foreach ($this->sections->findBy(['id' => $hidden]) as $section) {
            for ($cursor = $section, $guard = 0; $cursor instanceof ForumSection && $guard++ < 32; $cursor = $cursor->getParent()) {
                if ($cursor->getId() === $board->getId()) {
                    return false;
                }
            }
        }

        return true;
    }

    /** @return list<int> boards the current viewer may not read */
    public function hiddenSectionIds(): array
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            return $this->hidden['guest'] ??= $this->collect(fn (ForumSection $s): bool => $this->guestCanRead($s) && $this->access->hasSectionAccess($s));
        }

        return $this->hidden['user'.$user->getId()] ??= $this->collect(function (ForumSection $section): bool {
            if (!$this->security->isGranted('forum.node.view', $section) || !$this->access->hasSectionAccess($section)) {
                return false;
            }
            for ($cursor = $section, $guard = 0; $cursor instanceof ForumSection && $guard++ < 32; $cursor = $cursor->getParent()) {
                $capability = (string) $cursor->getRequiredCapability();
                if ($capability !== '' && !$this->security->isGranted($capability)) {
                    return false;
                }
            }

            return true;
        });
    }

    /** @return list<int> boards closed to an anonymous crawler, whoever is asking (sitemap) */
    public function guestHiddenSectionIds(): array
    {
        return $this->hidden['crawler'] ??= $this->collect(function (ForumSection $section): bool {
            for ($cursor = $section, $guard = 0; $cursor instanceof ForumSection && $guard++ < 32; $cursor = $cursor->getParent()) {
                if ($cursor->isPassworded()) {
                    return false;
                }
            }

            return $this->guestCanRead($section);
        });
    }

    /** @param list<int>|null $hidden defaults to the current viewer's */
    public function exclude(QueryBuilder $qb, string $topicAlias = 't', ?array $hidden = null): void
    {
        $hidden ??= $this->hiddenSectionIds();
        if ($hidden !== []) {
            $qb->andWhere('IDENTITY('.$topicAlias.'.section) NOT IN (:cpHiddenSections)')
                ->setParameter('cpHiddenSections', $hidden);
        }
    }

    public function reset(): void
    {
        $this->hidden = [];
    }

    private function guestCanRead(ForumSection $section): bool
    {
        if (!(bool) $this->settings->get('forum.allow_guest_view', true) || !$this->permissions->isAllowed($section, null, 'view')) {
            return false;
        }

        for ($cursor = $section, $guard = 0; $cursor instanceof ForumSection && $guard++ < 32; $cursor = $cursor->getParent()) {
            if ((string) $cursor->getRequiredCapability() !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * @param \Closure(ForumSection): bool $readable
     *
     * @return list<int>
     */
    private function collect(\Closure $readable): array
    {
        $ids = [];
        foreach ($this->sections->findAll() as $section) {
            if (!$readable($section)) {
                $ids[] = (int) $section->getId();
            }
        }

        return $ids;
    }
}
