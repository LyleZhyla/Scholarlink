-- Store clear reason when an application is rejected, disqualified, or auto-closed (e.g., dual scholarship restriction)
-- Created: 2026-12-15

ALTER TABLE `application`
    ADD COLUMN IF NOT EXISTS `RejectionReason` TEXT NULL AFTER `AppealDeadline`;
