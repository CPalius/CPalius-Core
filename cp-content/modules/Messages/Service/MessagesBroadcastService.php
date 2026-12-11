<?php

declare(strict_types=1);

namespace Modules\Messages\Service;

use App\Core\Account\AccountRegistrationService;
use App\Core\Mail\Template\MailTemplateRenderer;
use App\Core\TextFormat\TextFormatProcessor;
use App\Core\TextFormat\TextFormatRegistry;
use App\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Modules\Messages\Entity\Message;
use Modules\Messages\Entity\MessageCampaign;
use Modules\Messages\Entity\MessageParticipant;
use Modules\Messages\Entity\MessageThread;
use Modules\Messages\Mail\MessagesMailTemplates;
use Psr\Log\LoggerInterface;

/**
 * Messages written once and sent to many members: operator broadcasts, and the welcome message every new member gets.
 *
 * The wording of both is a CPalius mail template (AACP > Mail templates: "messages.broadcast", "messages.welcome"),
 * so the operator owns the format; a broadcast supplies only the subject and the body that the template frames.
 * Delivery runs in chunks of 100 from the messages.dispatch cron job, never inside a request, and writes the
 * thread directly: a broadcast is not a member writing to a member, so quotas, flood limits and "who may message
 * me" privacy do not apply. A member's mute setting and the notifications switch still decide whether mail goes out.
 */
final class MessagesBroadcastService
{
    public const CHUNK = 100;
    /** A welcome is for people who just registered: an account older than this is never greeted late. */
    public const WELCOME_WINDOW_DAYS = 14;
    private const FORMAT = TextFormatRegistry::RESTRICTED;
    private const CONTEXT = 'campaign';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MailTemplateRenderer $renderer,
        private readonly TextFormatProcessor $textFormats,
        private readonly MessagesNotificationService $notifications,
        private readonly MessagesConfig $config,
        private readonly AccountRegistrationService $registration,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function create(User $sender, string $subject, string $body, string $audience, ?int $days): MessageCampaign
    {
        $subject = trim(mb_substr($subject, 0, 191));
        $body = trim($body);
        if ($subject === '' || trim(strip_tags($body)) === '') {
            throw new MessagesDeniedException('messages.broadcast.error.empty');
        }

        $campaign = (new MessageCampaign(MessageCampaign::KIND_BROADCAST, $subject, $body, $sender))->setAudience($audience, $days);
        $campaign->setTotalCount($this->countAudience($campaign));
        $this->em->persist($campaign);
        $this->em->flush();

        return $campaign;
    }

    public function cancel(MessageCampaign $campaign): void
    {
        if ($campaign->isOpen() && $campaign->getKind() === MessageCampaign::KIND_BROADCAST) {
            $campaign->setStatus(MessageCampaign::STATUS_CANCELLED);
            $this->em->flush();
        }
    }

    /** Members a campaign will reach, before eligibility is checked one by one. */
    public function countAudience(MessageCampaign $campaign): int
    {
        [$where, $params] = $this->audienceWhere($campaign, 0);

        return (int) $this->db()->fetchOne('SELECT COUNT(*) FROM cp_users u WHERE '.$where, $params);
    }

    /** What the cron job calls: open broadcasts first, then the welcome sweep. Returns the number of messages written. */
    public function dispatchDue(int $budgetSeconds = 40): int
    {
        $deadline = microtime(true) + $budgetSeconds;
        $written = 0;

        $ids = $this->db()->fetchFirstColumn(
            'SELECT id FROM cp_message_campaigns WHERE kind = ? AND status IN (?, ?) ORDER BY id',
            [MessageCampaign::KIND_BROADCAST, MessageCampaign::STATUS_QUEUED, MessageCampaign::STATUS_SENDING],
        );
        foreach ($ids as $id) {
            while (microtime(true) < $deadline) {
                $campaign = $this->em->find(MessageCampaign::class, (int) $id);
                if (!$campaign instanceof MessageCampaign || !$campaign->isOpen()) {
                    break;
                }
                $done = $this->sendChunk($campaign, $written);
                $this->em->clear();
                if ($done) {
                    break;
                }
            }
        }

        if (microtime(true) < $deadline) {
            $written += $this->welcomeSweep();
        }

        return $written;
    }

    /** One chunk of a broadcast. True when the audience is exhausted. */
    private function sendChunk(MessageCampaign $campaign, int &$written): bool
    {
        $sender = $campaign->getSender();
        if (!$sender instanceof User) {
            // The operator's account is gone: nobody to send as.
            $campaign->setStatus(MessageCampaign::STATUS_CANCELLED);
            $this->em->flush();

            return true;
        }
        $campaign->setStatus(MessageCampaign::STATUS_SENDING);

        [$where, $params] = $this->audienceWhere($campaign, $campaign->getCursorUserId());
        $ids = $this->db()->fetchFirstColumn('SELECT u.id FROM cp_users u WHERE '.$where.' ORDER BY u.id LIMIT '.self::CHUNK, $params);
        if ($ids === []) {
            $campaign->setStatus(MessageCampaign::STATUS_DONE);
            $this->em->flush();

            return true;
        }

        $sent = $skipped = 0;
        foreach ($this->em->getRepository(User::class)->findBy(['id' => $ids], ['id' => 'ASC']) as $member) {
            if ($this->eligible($member) && $this->deliver($campaign, $sender, $member)) {
                ++$sent;
            } else {
                ++$skipped;
            }
        }

        $campaign->record($sent, $skipped)->setCursorUserId((int) max($ids));
        $this->em->flush();
        $written += $sent;

        return \count($ids) < self::CHUNK;
    }

    /**
     * Greets members who registered after the welcome message was switched on. The first run only records where the
     * member list stood at that moment (the floor), so nobody who joined earlier is greeted retroactively.
     */
    public function welcomeSweep(): int
    {
        if (!$this->config->welcomeEnabled()) {
            return 0;
        }
        $sender = $this->config->welcomeSenderId() > 0 ? $this->em->find(User::class, $this->config->welcomeSenderId()) : null;
        if (!$sender instanceof User) {
            return 0;
        }

        $campaign = $this->em->getRepository(MessageCampaign::class)->findOneBy(['kind' => MessageCampaign::KIND_WELCOME]);
        if (!$campaign instanceof MessageCampaign) {
            $campaign = new MessageCampaign(MessageCampaign::KIND_WELCOME, '', '', $sender);
            $campaign->setStatus(MessageCampaign::STATUS_ACTIVE)
                ->setCursorUserId((int) $this->db()->fetchOne('SELECT COALESCE(MAX(id), 0) FROM cp_users'));
            $this->em->persist($campaign);
            $this->em->flush();

            return 0;
        }
        $campaign->setSender($sender);

        $ids = $this->db()->fetchFirstColumn(
            'SELECT u.id FROM cp_users u
             WHERE u.id > ? AND u.status = ? AND u.created_at >= ? AND u.id <> ?
               AND NOT EXISTS (SELECT 1 FROM cp_message_deliveries d WHERE d.campaign_id = ? AND d.user_id = u.id)
             ORDER BY u.id LIMIT '.self::CHUNK,
            [
                $campaign->getCursorUserId(),
                User::STATUS_ACTIVE,
                (new \DateTimeImmutable('-'.self::WELCOME_WINDOW_DAYS.' days'))->format('Y-m-d H:i:s'),
                (int) $sender->getId(),
                (int) $campaign->getId(),
            ],
        );

        $sent = 0;
        foreach ($ids === [] ? [] : $this->em->getRepository(User::class)->findBy(['id' => $ids], ['id' => 'ASC']) as $member) {
            // Not eligible yet (e-mail unconfirmed, awaiting approval): left for the next run, until the window closes.
            if ($this->eligible($member) && $this->deliver($campaign, $sender, $member)) {
                ++$sent;
            }
        }
        if ($sent > 0) {
            $campaign->record($sent, 0);
            $this->em->flush();
        }

        return $sent;
    }

    /** Active, e-mail confirmed when the site asks for it, and not waiting for approval. */
    private function eligible(User $member): bool
    {
        if (!$member->isActive() || $member->isRegistrationPendingApproval()) {
            return false;
        }

        return !$this->registration->isEmailVerificationRequired() || $member->isEmailVerified();
    }

    private function deliver(MessageCampaign $campaign, User $sender, User $member): bool
    {
        if ($member->getId() === $sender->getId()) {
            return false;
        }

        $inserted = $this->db()->executeStatement(
            'INSERT IGNORE INTO cp_message_deliveries (campaign_id, user_id, thread_id, created_at) VALUES (?, ?, NULL, ?)',
            [(int) $campaign->getId(), (int) $member->getId(), (new \DateTimeImmutable())->format('Y-m-d H:i:s')],
        );
        if ($inserted === 0) {
            return false; // already delivered: the primary key is the second guard
        }

        try {
            $rendered = $campaign->getKind() === MessageCampaign::KIND_WELCOME
                ? $this->renderer->render(MessagesMailTemplates::WELCOME, null, [], ['user' => $member])
                : $this->renderer->render(MessagesMailTemplates::BROADCAST, null, [
                    'subject' => $campaign->getSubject(),
                    'body' => $campaign->getBody(),
                ], ['user' => $member]);

            $body = trim($this->textFormats->sanitizeForStorage($rendered->html, self::FORMAT));
            if ($body === '') {
                throw new \RuntimeException('The template rendered an empty message.');
            }

            $thread = new MessageThread(
                MessageThread::pairKey((int) $sender->getId(), (int) $member->getId(), self::CONTEXT, (int) $campaign->getId()),
                $sender,
                mb_substr($rendered->subject, 0, 191),
            );
            $thread->setContext(self::CONTEXT, (int) $campaign->getId(), null, null);
            new MessageParticipant($thread, $sender);
            new MessageParticipant($thread, $member);
            $message = new Message($thread, $sender, $body, self::FORMAT);
            $thread->participantFor($sender)?->markRead();
            $recipientState = $thread->participantFor($member);
            $recipientState?->incrementUnread();

            $this->em->persist($thread);
            $this->em->flush();
            $this->db()->executeStatement(
                'UPDATE cp_message_deliveries SET thread_id = ? WHERE campaign_id = ? AND user_id = ?',
                [(int) $thread->getId(), (int) $campaign->getId(), (int) $member->getId()],
            );

            if ($recipientState !== null && !$recipientState->isMuted()) {
                $this->notifications->notifyNewMessage($message, $member);
            }

            return true;
        } catch (\Throwable $e) {
            // One bad delivery must not stop the rest. The row stays, so this member is not retried forever.
            $this->logger->error('Message campaign delivery failed.', ['campaign' => $campaign->getId(), 'user' => $member->getId(), 'error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * @return array{0: string, 1: list<int|string>}
     */
    private function audienceWhere(MessageCampaign $campaign, int $after): array
    {
        $where = 'u.status = ? AND u.id > ?';
        $params = [User::STATUS_ACTIVE, $after];

        if ($campaign->getAudience() === MessageCampaign::AUDIENCE_NEW && $campaign->getAudienceDays() !== null) {
            $where .= ' AND u.created_at >= ?';
            $params[] = (new \DateTimeImmutable('-'.$campaign->getAudienceDays().' days'))->format('Y-m-d H:i:s');
        }
        if ($campaign->getSender() instanceof User) {
            $where .= ' AND u.id <> ?';
            $params[] = (int) $campaign->getSender()->getId();
        }
        if ($campaign->getId() !== null) {
            $where .= ' AND NOT EXISTS (SELECT 1 FROM cp_message_deliveries d WHERE d.campaign_id = ? AND d.user_id = u.id)';
            $params[] = (int) $campaign->getId();
        }

        return [$where, $params];
    }

    private function db(): Connection
    {
        return $this->em->getConnection();
    }
}
