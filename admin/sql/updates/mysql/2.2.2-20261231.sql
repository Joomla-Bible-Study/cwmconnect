-- Profile enquiries, one row per message, so the limit of five an hour holds
-- for the account however it signs in instead of starting again with each
-- session. Rows older than a day are pruned as new ones are added.
--
-- Safe to run again.

CREATE TABLE IF NOT EXISTS `#__cwmconnect_enquiry_log` (
    `id`      INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` INT UNSIGNED NOT NULL,
    `sent_at` DATETIME     NOT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_user_time` (`user_id`, `sent_at`)
)
    ENGINE          = InnoDB
    DEFAULT CHARSET = utf8mb4
    DEFAULT COLLATE = utf8mb4_unicode_ci;
