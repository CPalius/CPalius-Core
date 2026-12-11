/*
    Broadcast and welcome campaigns.

    A campaign is one message written once and delivered to many members in chunks of 100 by the
    messages.dispatch cron job. cp_message_deliveries holds one row per (campaign, member): the primary
    key is the second guard against a double delivery, next to the cursor on the campaign itself.
    Block comments only, see 001_messages.sql.
*/
CREATE TABLE IF NOT EXISTS cp_message_campaigns (
    id INT AUTO_INCREMENT NOT NULL,
    kind VARCHAR(16) NOT NULL,
    subject VARCHAR(191) NOT NULL,
    body LONGTEXT NOT NULL,
    audience VARCHAR(24) NOT NULL,
    audience_days INT DEFAULT NULL,
    sender_id INT DEFAULT NULL,
    status VARCHAR(16) NOT NULL,
    total_count INT NOT NULL,
    sent_count INT NOT NULL,
    skipped_count INT NOT NULL,
    cursor_user_id INT NOT NULL,
    created_at DATETIME NOT NULL,
    started_at DATETIME DEFAULT NULL,
    finished_at DATETIME DEFAULT NULL,
    INDEX idx_message_campaign_status (status, kind),
    PRIMARY KEY(id),
    CONSTRAINT fk_message_campaign_sender FOREIGN KEY (sender_id) REFERENCES cp_users (id) ON DELETE SET NULL
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB;
CREATE TABLE IF NOT EXISTS cp_message_deliveries (
    campaign_id INT NOT NULL,
    user_id INT NOT NULL,
    thread_id INT DEFAULT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY(campaign_id, user_id),
    CONSTRAINT fk_message_delivery_campaign FOREIGN KEY (campaign_id) REFERENCES cp_message_campaigns (id) ON DELETE CASCADE
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB;
