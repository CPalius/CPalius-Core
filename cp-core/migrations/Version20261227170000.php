<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * FloodService used to keep each event/identifier's hit timestamps as one array, read and
 * rewritten whole on every attempt — two requests arriving together both read the same "before"
 * list and the loser's extra attempt is never recorded. Every abuse limiter in the app goes
 * through this (login, 2FA, the AACP gate, password reset, registration), so a burst of
 * concurrent requests could buy more attempts than the configured limit allows.
 *
 * One row per attempt makes the write itself (INSERT) immune to this: there is nothing to read
 * first, so there is nothing for a concurrent writer to overwrite. Old rows are pruned by
 * SecurityMaintenanceTask like every other housekeeping job already is.
 */
final class Version20261227170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds cp_flood_hits: one row per abuse-limiter attempt, replacing the racy array-in-cache counter.';
    }

    public function up(Schema $schema): void
    {
        $sm = $this->connection->createSchemaManager();

        if (!$sm->tablesExist(['cp_flood_hits'])) {
            $this->addSql('CREATE TABLE cp_flood_hits (
                id BIGINT AUTO_INCREMENT NOT NULL,
                key_hash VARCHAR(64) NOT NULL,
                created_at DATETIME NOT NULL,
                INDEX idx_flood_hits_key_created (key_hash, created_at),
                PRIMARY KEY(id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        }
    }

    public function down(Schema $schema): void
    {
        $sm = $this->connection->createSchemaManager();

        if ($sm->tablesExist(['cp_flood_hits'])) {
            $this->addSql('DROP TABLE cp_flood_hits');
        }
    }
}
