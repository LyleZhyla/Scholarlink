-- Async database-backed email queue for fast non-blocking email delivery with SMTP KeepAlive
-- Created: 2026-12-15

CREATE TABLE IF NOT EXISTS `email_queue` (
    `QueueID` BIGINT AUTO_INCREMENT PRIMARY KEY,
    `JobType` VARCHAR(32) NOT NULL DEFAULT 'html',
    `RecipientEmail` VARCHAR(255) NOT NULL,
    `RecipientName` VARCHAR(160) NOT NULL DEFAULT '',
    `Subject` VARCHAR(255) NOT NULL DEFAULT '',
    `BodyHtml` MEDIUMTEXT NULL,
    `BodyText` TEXT NULL,
    `PayloadJson` TEXT NULL,
    `BroadcastID` INT NULL,
    `Status` ENUM('Pending','Processing','Sent','Failed') NOT NULL DEFAULT 'Pending',
    `Attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `LastError` TEXT NULL,
    `CreatedAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `SentAt` DATETIME NULL,
    KEY `idx_mail_queue_status` (`Status`, `CreatedAt`),
    KEY `idx_mail_queue_broadcast` (`BroadcastID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
