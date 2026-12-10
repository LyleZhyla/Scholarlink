-- ============================================================================
-- ScholarLink Legacy Table Cleanup & Notification Consolidation (2026-12-10)
--
-- What this migration does:
--   1. Migrates all rows from `system_notifications` into unified `notifications`
--   2. Drops the redundant `system_notifications` table
--   3. Drops dead legacy scoring tables `score` and `criteria` (replaced by
--      `scholarship_criteria`, `application_scorecards`, and `application_score_items`)
-- ============================================================================

-- 1. Preserve all existing system_notifications rows inside `notifications`
INSERT INTO `notifications` (`UserID`, `Title`, `Message`, `Type`, `IsRead`, `CreatedAt`)
SELECT sn.`RecipientID`, sn.`Title`, sn.`Message`, 'warning', COALESCE(sn.`IsRead`, 0), COALESCE(sn.`DateCreated`, NOW())
FROM `system_notifications` sn
JOIN `users` u ON u.`UserID` = sn.`RecipientID`;

-- 2. Drop the redundant `system_notifications` table
DROP TABLE IF EXISTS `system_notifications`;

-- 3. Drop obsolete legacy scoring tables (`score` references `criteria`, so drop `score` first)
DROP TABLE IF EXISTS `score`;
DROP TABLE IF EXISTS `criteria`;
