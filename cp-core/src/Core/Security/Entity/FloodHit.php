<?php

declare(strict_types=1);

namespace App\Core\Security\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * One row per FloodService::register() call. FloodService talks to this table directly through
 * DBAL (the INSERT/COUNT pair is the point: see FloodService's class docblock), never through
 * this entity or its repository. The entity exists only so Doctrine's schema tooling — migrations
 * diff, and the SchemaTool reset every integration test runs between tests — knows this table is
 * part of the mapping and keeps recreating it. Without it, a test suite's "drop everything, then
 * recreate every mapped table" reset would drop cp_flood_hits and never bring it back, silently
 * turning every flood-protected endpoint fail-closed for the rest of that run.
 */
#[ORM\Entity]
#[ORM\Table(name: 'cp_flood_hits')]
#[ORM\Index(columns: ['key_hash', 'created_at'], name: 'idx_flood_hits_key_created')]
class FloodHit
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'bigint')]
    private ?string $id = null;

    #[ORM\Column(name: 'key_hash', type: 'string', length: 64)]
    private string $keyHash;

    #[ORM\Column(name: 'created_at', type: 'datetime')]
    private \DateTimeInterface $createdAt;

    public function getId(): ?int
    {
        return $this->id !== null ? (int) $this->id : null;
    }
}
