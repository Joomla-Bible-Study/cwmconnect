-- Requests an administrator reviews before anything changes: someone asks to
-- hide details of a directory entry no account is linked to, or the whole
-- entry, or asks for their own account to be linked to it. A linked member
-- controls their own entry in My Profile and never needs one.
--
-- Both statements are safe to run again.

CREATE TABLE IF NOT EXISTS `#__cwmconnect_requests` (
    `id`            INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    `member_id`     INT UNSIGNED  NOT NULL,
    `user_id`       INT UNSIGNED  NOT NULL,
    `type`          VARCHAR(10)   NOT NULL,
    `hide_entry`    TINYINT(1)    NOT NULL DEFAULT 0,
    `hidden_fields` VARCHAR(255)  NOT NULL DEFAULT '',
    `message`       VARCHAR(1000) NOT NULL DEFAULT '',
    `status`        VARCHAR(10)   NOT NULL DEFAULT 'pending',
    `created`       DATETIME      NOT NULL,
    `reviewed_by`   INT UNSIGNED  NOT NULL DEFAULT 0,
    `reviewed_at`   DATETIME      NULL DEFAULT NULL,
    `review_note`   VARCHAR(1000) NOT NULL DEFAULT '',
    PRIMARY KEY (`id`),
    KEY `idx_status` (`status`),
    KEY `idx_member` (`member_id`),
    KEY `idx_user` (`user_id`)
)
    ENGINE          = InnoDB
    DEFAULT CHARSET = utf8mb4
    DEFAULT COLLATE = utf8mb4_unicode_ci;

-- The notices, editable under System > Mail Templates.

INSERT IGNORE INTO `#__mail_templates` (`template_id`, `extension`, `language`, `subject`, `body`, `htmlbody`, `attachments`, `params`)
VALUES
    ('com_cwmconnect.request.submitted', 'com_cwmconnect', '', 'COM_CWMCONNECT_MAIL_REQUEST_SUBMITTED_SUBJECT', 'COM_CWMCONNECT_MAIL_REQUEST_SUBMITTED_BODY', '', '', '{"tags":["sitename","requester","requester_email","member","request","message","url"]}'),
    ('com_cwmconnect.request.approved', 'com_cwmconnect', '', 'COM_CWMCONNECT_MAIL_REQUEST_APPROVED_SUBJECT', 'COM_CWMCONNECT_MAIL_REQUEST_APPROVED_BODY', '', '', '{"tags":["sitename","name","member","request","note","url"]}'),
    ('com_cwmconnect.request.declined', 'com_cwmconnect', '', 'COM_CWMCONNECT_MAIL_REQUEST_DECLINED_SUBJECT', 'COM_CWMCONNECT_MAIL_REQUEST_DECLINED_BODY', '', '', '{"tags":["sitename","name","member","request","note"]}');
