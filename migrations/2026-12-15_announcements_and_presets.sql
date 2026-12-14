-- Broadcast Announcements & Saved System Report Presets
-- Created: 2026-12-15

CREATE TABLE IF NOT EXISTS `broadcast_announcements` (
    `BroadcastID` INT AUTO_INCREMENT PRIMARY KEY,
    `SenderID` INT NOT NULL,
    `SenderRole` VARCHAR(30) NOT NULL,
    `Title` VARCHAR(200) NOT NULL,
    `Message` TEXT NOT NULL,
    `NotificationType` VARCHAR(20) NOT NULL DEFAULT 'info',
    `TargetScholarshipID` INT NULL,
    `TargetStatus` VARCHAR(40) NOT NULL DEFAULT '',
    `TargetProgram` VARCHAR(40) NOT NULL DEFAULT '',
    `SendEmail` TINYINT(1) NOT NULL DEFAULT 0,
    `RecipientCount` INT NOT NULL DEFAULT 0,
    `EmailsSent` INT NOT NULL DEFAULT 0,
    `CreatedAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY `idx_broadcast_created` (`CreatedAt`),
    KEY `idx_broadcast_sender` (`SenderID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `report_presets` (
    `PresetID` INT AUTO_INCREMENT PRIMARY KEY,
    `UserID` INT NOT NULL,
    `PresetName` VARCHAR(120) NOT NULL,
    `ReportType` VARCHAR(40) NOT NULL DEFAULT 'scholars',
    `ScholarshipID` INT NULL,
    `FiltersJson` TEXT NOT NULL,
    `ColumnsCsv` TEXT NULL,
    `IsShared` TINYINT(1) NOT NULL DEFAULT 0,
    `CreatedAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY `idx_preset_user` (`UserID`, `CreatedAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
