<?php

declare(strict_types=1);

namespace Modules\Messages\Entity;

use App\Entity\User;
use Doctrine\ORM\Mapping as ORM;

/**
 * One message written once and delivered to many members. kind "broadcast" is sent by an operator on request;
 * kind "welcome" is the standing campaign that greets every member who registers after it was switched on.
 */
#[ORM\Entity]
#[ORM\Table(name: 'cp_message_campaigns')]
#[ORM\Index(columns: ['status', 'kind'], name: 'idx_message_campaign_status')]
class MessageCampaign
{
    public const KIND_BROADCAST = 'broadcast';
    public const KIND_WELCOME = 'welcome';

    public const AUDIENCE_ALL = 'all';
    public const AUDIENCE_NEW = 'new';
    public const AUDIENCES = [self::AUDIENCE_ALL, self::AUDIENCE_NEW];

    public const STATUS_QUEUED = 'queued';
    public const STATUS_SENDING = 'sending';
    public const STATUS_DONE = 'done';
    public const STATUS_CANCELLED = 'cancelled';
    /** The standing welcome campaign never finishes. */
    public const STATUS_ACTIVE = 'active';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(type: 'string', length: 16)]
    private string $kind;

    #[ORM\Column(type: 'string', length: 191)]
    private string $subject;

    #[ORM\Column(type: 'text')]
    private string $body;

    #[ORM\Column(type: 'string', length: 24)]
    private string $audience = self::AUDIENCE_ALL;

    #[ORM\Column(name: 'audience_days', type: 'integer', nullable: true)]
    private ?int $audienceDays = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'sender_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?User $sender = null;

    #[ORM\Column(type: 'string', length: 16)]
    private string $status = self::STATUS_QUEUED;

    #[ORM\Column(name: 'total_count', type: 'integer')]
    private int $totalCount = 0;

    #[ORM\Column(name: 'sent_count', type: 'integer')]
    private int $sentCount = 0;

    #[ORM\Column(name: 'skipped_count', type: 'integer')]
    private int $skippedCount = 0;

    #[ORM\Column(name: 'cursor_user_id', type: 'integer')]
    private int $cursorUserId = 0;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'started_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $startedAt = null;

    #[ORM\Column(name: 'finished_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $finishedAt = null;

    public function __construct(string $kind, string $subject, string $body, ?User $sender)
    {
        $this->kind = $kind;
        $this->subject = $subject;
        $this->body = $body;
        $this->sender = $sender;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getKind(): string
    {
        return $this->kind;
    }

    public function getSubject(): string
    {
        return $this->subject;
    }

    public function getBody(): string
    {
        return $this->body;
    }

    public function getAudience(): string
    {
        return $this->audience;
    }

    public function getAudienceDays(): ?int
    {
        return $this->audienceDays;
    }

    public function setAudience(string $audience, ?int $days): self
    {
        $this->audience = \in_array($audience, self::AUDIENCES, true) ? $audience : self::AUDIENCE_ALL;
        $this->audienceDays = $this->audience === self::AUDIENCE_NEW ? max(1, (int) $days) : null;

        return $this;
    }

    public function getSender(): ?User
    {
        return $this->sender;
    }

    public function setSender(?User $sender): self
    {
        $this->sender = $sender;

        return $this;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): self
    {
        $this->status = $status;
        if ($status === self::STATUS_SENDING && $this->startedAt === null) {
            $this->startedAt = new \DateTimeImmutable();
        }
        if (\in_array($status, [self::STATUS_DONE, self::STATUS_CANCELLED], true)) {
            $this->finishedAt = new \DateTimeImmutable();
        }

        return $this;
    }

    public function isOpen(): bool
    {
        return \in_array($this->status, [self::STATUS_QUEUED, self::STATUS_SENDING, self::STATUS_ACTIVE], true);
    }

    public function getTotalCount(): int
    {
        return $this->totalCount;
    }

    public function setTotalCount(int $totalCount): self
    {
        $this->totalCount = $totalCount;

        return $this;
    }

    public function getSentCount(): int
    {
        return $this->sentCount;
    }

    public function getSkippedCount(): int
    {
        return $this->skippedCount;
    }

    public function record(int $sent, int $skipped): self
    {
        $this->sentCount += $sent;
        $this->skippedCount += $skipped;

        return $this;
    }

    public function getCursorUserId(): int
    {
        return $this->cursorUserId;
    }

    public function setCursorUserId(int $cursorUserId): self
    {
        $this->cursorUserId = $cursorUserId;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getStartedAt(): ?\DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function getFinishedAt(): ?\DateTimeImmutable
    {
        return $this->finishedAt;
    }

    public function setContent(string $subject, string $body): self
    {
        $this->subject = $subject;
        $this->body = $body;

        return $this;
    }
}
