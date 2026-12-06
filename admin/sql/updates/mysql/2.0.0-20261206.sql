-- Invitations an administrator emails to members whose directory email no
-- other entry has. The link in the email lets them make an account, or sign
-- in to theirs, and links it to their entry. Only a hash of the link's token
-- is kept; a newer invitation for the same entry replaces an older one.
--
-- Both statements are safe to run again.

CREATE TABLE IF NOT EXISTS `#__cwmconnect_invitations` (
    `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `member_id`  INT UNSIGNED NOT NULL,
    `email`      VARCHAR(255) NOT NULL,
    `token_hash` CHAR(64)     NOT NULL,
    `created`    DATETIME     NOT NULL,
    `created_by` INT UNSIGNED NOT NULL DEFAULT 0,
    `expires`    DATETIME     NOT NULL,
    `accepted`   DATETIME     NULL DEFAULT NULL,
    `user_id`    INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `idx_token` (`token_hash`),
    KEY `idx_member` (`member_id`),
    KEY `idx_user` (`user_id`)
)
    ENGINE          = InnoDB
    DEFAULT CHARSET = utf8mb4
    DEFAULT COLLATE = utf8mb4_unicode_ci;

-- The invitation email, editable under System > Mail Templates.

INSERT IGNORE INTO `#__mail_templates` (`template_id`, `extension`, `language`, `subject`, `body`, `htmlbody`, `attachments`, `params`)
VALUES
    ('com_cwmconnect.invitation', 'com_cwmconnect', '', 'COM_CWMCONNECT_MAIL_INVITATION_SUBJECT', 'COM_CWMCONNECT_MAIL_INVITATION_BODY', '', '', '{"tags":["sitename","name","link","expires"]}');
