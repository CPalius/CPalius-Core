<?php

declare(strict_types=1);

namespace App\Core\Notification\Repository;

use App\Core\Notification\Entity\Notification;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Notification>
 */
class NotificationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Notification::class);
    }

    /** @return list<string> */
    public function dedupeKeys(string $eventKey): array
    {
        return array_values(array_map('strval', $this->createQueryBuilder('n')
            ->select('DISTINCT n.dedupeKey')
            ->where('n.eventKey = :event')->andWhere('n.dedupeKey IS NOT NULL')
            ->setParameter('event', $eventKey)
            ->getQuery()->getSingleColumnResult()));
    }

    /** @param list<string> $keys */
    public function deleteByDedupeKeys(string $eventKey, array $keys): void
    {
        if ($keys === []) {
            return;
        }
        $this->createQueryBuilder('n')->delete()
            ->where('n.eventKey = :event')->andWhere('n.dedupeKey IN (:keys)')
            ->setParameter('event', $eventKey)->setParameter('keys', $keys)
            ->getQuery()->execute();
    }

    public function findByDedupe(User $user, string $eventKey, string $dedupeKey): ?Notification
    {
        return $this->findOneBy([
            'user' => $user,
            'eventKey' => $eventKey,
            'dedupeKey' => $dedupeKey,
        ]);
    }

    /**
     * @return list<Notification>
     */
    public function findForUser(User $user, int $limit = 50, int $offset = 0): array
    {
        /** @var list<Notification> $rows */
        $rows = $this->createQueryBuilder('n')
            ->andWhere('n.user = :user')
            ->setParameter('user', $user)
            ->orderBy('n.createdAt', 'DESC')
            ->setFirstResult(max(0, $offset))
            ->setMaxResults(max(1, min(100, $limit)))
            ->getQuery()
            ->getResult();

        return $rows;
    }

    public function countForUser(User $user, bool $unreadOnly = false): int
    {
        $qb = $this->createQueryBuilder('n')
            ->select('COUNT(n.id)')
            ->andWhere('n.user = :user')
            ->setParameter('user', $user);

        if ($unreadOnly) {
            $qb->andWhere('n.readAt IS NULL');
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * @return list<Notification>
     */
    public function findPageForUser(User $user, int $limit, int $offset, bool $unreadOnly = false): array
    {
        $qb = $this->createQueryBuilder('n')
            ->andWhere('n.user = :user')
            ->setParameter('user', $user)
            ->orderBy('n.createdAt', 'DESC')
            ->addOrderBy('n.id', 'DESC')
            ->setFirstResult(max(0, $offset))
            ->setMaxResults(max(1, min(100, $limit)));

        if ($unreadOnly) {
            $qb->andWhere('n.readAt IS NULL');
        }

        /** @var list<Notification> $rows */
        $rows = $qb->getQuery()->getResult();

        return $rows;
    }

    public function countUnread(User $user): int
    {
        return (int) $this->createQueryBuilder('n')
            ->select('COUNT(n.id)')
            ->andWhere('n.user = :user')
            ->andWhere('n.readAt IS NULL')
            ->setParameter('user', $user)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function countUnreadExceptEventPrefix(User $user, string $excludePrefix): int
    {
        return (int) $this->createQueryBuilder('n')
            ->select('COUNT(n.id)')
            ->andWhere('n.user = :user')
            ->andWhere('n.readAt IS NULL')
            ->andWhere('n.eventKey NOT LIKE :prefix')
            ->setParameter('user', $user)
            ->setParameter('prefix', $excludePrefix.'%')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @return list<Notification>
     */
    public function findForUserExceptEventPrefix(User $user, string $excludePrefix, int $limit = 50, int $offset = 0): array
    {
        /** @var list<Notification> $rows */
        $rows = $this->createQueryBuilder('n')
            ->andWhere('n.user = :user')
            ->andWhere('n.eventKey NOT LIKE :prefix')
            ->setParameter('user', $user)
            ->setParameter('prefix', $excludePrefix.'%')
            ->orderBy('n.createdAt', 'DESC')
            ->addOrderBy('n.id', 'DESC')
            ->setFirstResult(max(0, $offset))
            ->setMaxResults(max(1, min(100, $limit)))
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * Header flyout only — read rows belong on the full inbox page.
     *
     * @return list<Notification>
     */
    public function findUnreadForUserExceptEventPrefix(User $user, string $excludePrefix, int $limit = 50): array
    {
        /** @var list<Notification> $rows */
        $rows = $this->createQueryBuilder('n')
            ->andWhere('n.user = :user')
            ->andWhere('n.readAt IS NULL')
            ->andWhere('n.eventKey NOT LIKE :prefix')
            ->setParameter('user', $user)
            ->setParameter('prefix', $excludePrefix.'%')
            ->orderBy('n.createdAt', 'DESC')
            ->addOrderBy('n.id', 'DESC')
            ->setMaxResults(max(1, min(100, $limit)))
            ->getQuery()
            ->getResult();

        return $rows;
    }

    public function latestIdExceptEventPrefix(User $user, string $excludePrefix): int
    {
        return (int) $this->createQueryBuilder('n')
            ->select('COALESCE(MAX(n.id), 0)')
            ->andWhere('n.user = :user')
            ->andWhere('n.eventKey NOT LIKE :prefix')
            ->setParameter('user', $user)
            ->setParameter('prefix', $excludePrefix.'%')
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function countUnreadByEventPrefix(User $user, string $eventPrefix): int
    {
        return (int) $this->createQueryBuilder('n')
            ->select('COUNT(n.id)')
            ->andWhere('n.user = :user')
            ->andWhere('n.readAt IS NULL')
            ->andWhere('n.eventKey LIKE :prefix')
            ->setParameter('user', $user)
            ->setParameter('prefix', $eventPrefix.'%')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @return list<Notification>
     */
    public function findForUserByEventPrefix(User $user, string $eventPrefix, int $limit = 50, int $offset = 0): array
    {
        /** @var list<Notification> $rows */
        $rows = $this->createQueryBuilder('n')
            ->andWhere('n.user = :user')
            ->andWhere('n.eventKey LIKE :prefix')
            ->setParameter('user', $user)
            ->setParameter('prefix', $eventPrefix.'%')
            ->orderBy('n.createdAt', 'DESC')
            ->setFirstResult(max(0, $offset))
            ->setMaxResults(max(1, min(100, $limit)))
            ->getQuery()
            ->getResult();

        return $rows;
    }

    public function createForUserByEventPrefixQueryBuilder(User $user, string $eventPrefix, ?string $exactEventKey = null): \Doctrine\ORM\QueryBuilder
    {
        $qb = $this->createQueryBuilder('n')
            ->andWhere('n.user = :user')
            ->andWhere('n.eventKey LIKE :prefix')
            ->setParameter('user', $user)
            ->setParameter('prefix', $eventPrefix.'%')
            ->orderBy('n.createdAt', 'DESC');

        if ($exactEventKey !== null && $exactEventKey !== '') {
            $qb->andWhere('n.eventKey = :eventKey')->setParameter('eventKey', $exactEventKey);
        }

        return $qb;
    }

    public function markAllReadByEventPrefix(User $user, string $eventPrefix): int
    {
        return $this->createQueryBuilder('n')
            ->update()
            ->set('n.readAt', ':now')
            ->andWhere('n.user = :user')
            ->andWhere('n.readAt IS NULL')
            ->andWhere('n.eventKey LIKE :prefix')
            ->setParameter('now', new \DateTimeImmutable())
            ->setParameter('user', $user)
            ->setParameter('prefix', $eventPrefix.'%')
            ->getQuery()
            ->execute();
    }

    public function markAllRead(User $user): int
    {
        return $this->createQueryBuilder('n')
            ->update()
            ->set('n.readAt', ':now')
            ->andWhere('n.user = :user')
            ->andWhere('n.readAt IS NULL')
            ->setParameter('now', new \DateTimeImmutable())
            ->setParameter('user', $user)
            ->getQuery()
            ->execute();
    }
}
