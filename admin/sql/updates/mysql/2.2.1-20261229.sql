-- Wrong shared access codes, counted per account and per address in the
-- database instead of in the session, so signing in again does not reset
-- the count. Rows older than a day are pruned as new ones are added.
--
-- Safe to run again.

CREATE TABLE IF NOT EXISTS `#__cwmconnect_redeem_attempts` (
    `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id`      INT UNSIGNED NOT NULL,
    `ip`           VARCHAR(45)  NOT NULL DEFAULT '',
    `attempted_at` DATETIME     NOT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_user_time` (`user_id`, `attempted_at`),
    KEY `idx_ip_time` (`ip`, `attempted_at`)
)
    ENGINE          = InnoDB
    DEFAULT CHARSET = utf8mb4
    DEFAULT COLLATE = utf8mb4_unicode_ci;
