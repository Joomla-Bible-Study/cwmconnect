-- The prepared copies of the printed directory: one row per copy (staff or
-- members, for a set of view levels), naming the file in the site's tmp
-- folder that holds it and the fingerprint of what it was built from.
--
-- Safe to run again.

CREATE TABLE IF NOT EXISTS `#__cwmconnect_pdf_copies` (
    `copy_key`       VARCHAR(40)  NOT NULL,
    `kind`           VARCHAR(10)  NOT NULL,
    `file`           VARCHAR(64)  NOT NULL DEFAULT '',
    `fingerprint`    CHAR(64)     NOT NULL DEFAULT '',
    `pages`          INT UNSIGNED NOT NULL DEFAULT 0,
    `built_at`       DATETIME     NULL     DEFAULT NULL,
    `building_since` DATETIME     NULL     DEFAULT NULL,
    PRIMARY KEY (`copy_key`)
)
    ENGINE          = InnoDB
    DEFAULT CHARSET = utf8mb4
    DEFAULT COLLATE = utf8mb4_unicode_ci;
