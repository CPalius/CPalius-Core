<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Separates the interface languages (panels, member screens, mail) from the public content
 * languages. Every existing row stays usable in the interface, including languages that are
 * switched off for content.
 */
final class Version20261224120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds cp_locales.is_interface.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->getTable('cp_locales')->hasColumn('is_interface')) {
            $this->addSql('ALTER TABLE cp_locales ADD is_interface TINYINT(1) DEFAULT 1 NOT NULL');
            // A language closed to readers stays closed in the panel too, unless the core is translated into it.
            $this->addSql("UPDATE cp_locales SET is_interface = 0 WHERE is_active = 0 AND code NOT IN ('en', 'tr')");
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->getTable('cp_locales')->hasColumn('is_interface')) {
            $this->addSql('ALTER TABLE cp_locales DROP is_interface');
        }
    }
}
