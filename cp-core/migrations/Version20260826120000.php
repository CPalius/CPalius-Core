<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Symfony\Component\String\Slugger\AsciiSlugger;

/**
 * Forum completion set: section icon, topic slug, and forum_post_reports moderation queue table.
 */
final class Version20260826120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds forum section icon, topic slug field, and post reporting table.';
    }

    /** The Forum module owns these tables (its own installer creates them); a site without it skips this step. */
    public function preUp(Schema $schema): void
    {
        $this->skipIf(!\App\Core\Module\ActiveModules::has(\Modules\Forum\ForumModule::class), 'Forum module is not active.');
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE forum_sections ADD icon VARCHAR(64) DEFAULT NULL');
        $this->addSql('ALTER TABLE forum_topics ADD slug VARCHAR(190) DEFAULT NULL');
        $this->addSql('CREATE INDEX idx_forum_topic_slug ON forum_topics (slug)');

        $this->addSql(<<<'SQL'
            CREATE TABLE forum_post_reports (
                id INT AUTO_INCREMENT NOT NULL,
                post_id INT NOT NULL,
                reporter_id INT DEFAULT NULL,
                reporter_name VARCHAR(100) DEFAULT NULL,
                reason LONGTEXT NOT NULL,
                status SMALLINT NOT NULL DEFAULT 0,
                resolved_by_id INT DEFAULT NULL,
                created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
                resolved_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
                INDEX idx_forum_post_report_status (status),
                INDEX IDX_FORUM_POST_REPORT_POST (post_id),
                INDEX IDX_FORUM_POST_REPORT_REPORTER (reporter_id),
                INDEX IDX_FORUM_POST_REPORT_RESOLVED_BY (resolved_by_id),
                PRIMARY KEY(id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
            SQL);

        $this->addSql('ALTER TABLE forum_post_reports ADD CONSTRAINT FK_FORUM_POST_REPORT_POST FOREIGN KEY (post_id) REFERENCES forum_posts (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE forum_post_reports ADD CONSTRAINT FK_FORUM_POST_REPORT_REPORTER FOREIGN KEY (reporter_id) REFERENCES users (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE forum_post_reports ADD CONSTRAINT FK_FORUM_POST_REPORT_RESOLVED_BY FOREIGN KEY (resolved_by_id) REFERENCES users (id) ON DELETE SET NULL');
    }

    /** Backfills topic slugs via AsciiSlugger in PHP (avoids MySQL 8+ REGEXP_REPLACE requirement). */
    public function postUp(Schema $schema): void
    {
        $slugger = new AsciiSlugger();
        $rows = $this->connection->fetchAllAssociative('SELECT id, title FROM forum_topics WHERE slug IS NULL OR slug = \'\'');

        foreach ($rows as $row) {
            $slug = mb_strtolower($slugger->slug((string) $row['title'])->toString());
            $this->connection->executeStatement(
                'UPDATE forum_topics SET slug = ? WHERE id = ?',
                [$slug !== '' ? $slug : 'konu', $row['id']],
            );
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE forum_post_reports DROP FOREIGN KEY FK_FORUM_POST_REPORT_RESOLVED_BY');
        $this->addSql('ALTER TABLE forum_post_reports DROP FOREIGN KEY FK_FORUM_POST_REPORT_REPORTER');
        $this->addSql('ALTER TABLE forum_post_reports DROP FOREIGN KEY FK_FORUM_POST_REPORT_POST');
        $this->addSql('DROP TABLE forum_post_reports');
        $this->addSql('DROP INDEX idx_forum_topic_slug ON forum_topics');
        $this->addSql('ALTER TABLE forum_topics DROP slug');
        $this->addSql('ALTER TABLE forum_sections DROP icon');
    }
}
