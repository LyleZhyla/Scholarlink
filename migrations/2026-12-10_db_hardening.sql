-- ============================================================================
-- ScholarLink Database Hardening Migration (2026-12-10)
-- Cross-platform (MariaDB / XAMPP Windows & LAMPP Linux)
--
-- What this migration does:
--   1. Cleans orphaned references & live data anomalies before adding constraints
--   2. Fixes column precision/sizing (TotalScore DECIMAL, LayoutJson TEXT, FileSize BIGINT UNSIGNED, user timestamps)
--   3. Adds high-impact missing indexes (audit_log, application, messages, notifications, users, uploads)
--   4. Adds missing foreign keys and unique constraints
--   5. Protects scholarship & financial disbursement tables from accidental ON DELETE CASCADE wipes
-- ============================================================================

-- ----------------------------------------------------------------------------
-- 1. PRE-CONSTRAINT DATA INTEGRITY CLEANUP
-- ----------------------------------------------------------------------------

-- Remove orphaned scholar_renewals referencing deleted applications or users
DELETE sr FROM `scholar_renewals` sr
LEFT JOIN `application` a ON a.ApplicationID = sr.ApplicationID
LEFT JOIN `users` u ON u.UserID = sr.UserID
WHERE a.ApplicationID IS NULL OR u.UserID IS NULL;

-- Preserve audit_log history while clearing UserID pointers to deleted accounts
UPDATE `audit_log` al
LEFT JOIN `users` u ON u.UserID = al.UserID
SET al.UserID = NULL
WHERE al.UserID IS NOT NULL AND u.UserID IS NULL;

-- Clear other nullable orphaned user/term pointers safely before adding FKs
UPDATE `application` a
LEFT JOIN `academic_terms` t ON t.TermID = a.TermID
SET a.TermID = NULL
WHERE a.TermID IS NOT NULL AND t.TermID IS NULL;

UPDATE `users` u
LEFT JOIN `program` p ON p.ProgramID = u.ProgramID
SET u.ProgramID = NULL
WHERE u.ProgramID IS NOT NULL AND p.ProgramID IS NULL;

UPDATE `users` u
LEFT JOIN `users` r ON r.UserID = u.ProviderAccessReviewedBy
SET u.ProviderAccessReviewedBy = NULL
WHERE u.ProviderAccessReviewedBy IS NOT NULL AND r.UserID IS NULL;

UPDATE `academic_terms` t
LEFT JOIN `users` u ON u.UserID = t.StartedBy
SET t.StartedBy = NULL
WHERE t.StartedBy IS NOT NULL AND u.UserID IS NULL;

UPDATE `profile_change_requests` pcr
LEFT JOIN `users` u ON u.UserID = pcr.ReviewedBy
SET pcr.ReviewedBy = NULL
WHERE pcr.ReviewedBy IS NOT NULL AND u.UserID IS NULL;

UPDATE `submitted_document_versions` sdv
LEFT JOIN `submitted_document` sd ON sd.SubmittedDocID = sdv.SubmittedDocID
SET sdv.SubmittedDocID = NULL
WHERE sdv.SubmittedDocID IS NOT NULL AND sd.SubmittedDocID IS NULL;

DELETE sn FROM `system_notifications` sn
LEFT JOIN `users` u ON u.UserID = sn.RecipientID
WHERE u.UserID IS NULL;

-- Sync scholarship.ProgramID into scholarship_programs junction table
INSERT IGNORE INTO `scholarship_programs` (`ScholarshipID`, `ProgramID`)
SELECT `ScholarshipID`, `ProgramID`
FROM `scholarship`
WHERE `ProgramID` IS NOT NULL;

-- Backfill missing DecisionAt on already-decided applications
UPDATE `application`
SET `DecisionAt` = COALESCE(`LastSavedAt`, `DateSubmitted`, NOW())
WHERE `Status` IN ('Approved', 'Rejected', 'Awarded', 'Denied')
  AND `DecisionAt` IS NULL;

-- Clear expired password-reset tokens
UPDATE `users`
SET `ResetToken` = NULL, `ResetTokenExpire` = NULL
WHERE `ResetToken` IS NOT NULL
  AND (`ResetTokenExpire` IS NULL OR `ResetTokenExpire` < NOW());

-- Clear invalid out-of-range student GPAs (Philippine GWA scale is 1.00 - 5.00)
UPDATE `users`
SET `GPA` = NULL
WHERE `Role` = 'Student'
  AND `GPA` IS NOT NULL
  AND (`GPA` < 1.00 OR `GPA` > 5.00);

-- Backfill academic_terms.Semester and SchoolYear from TermName where missing
UPDATE `academic_terms`
SET
    `Semester` = COALESCE(`Semester`, NULLIF(TRIM(SUBSTRING_INDEX(`TermName`, ' AY ', 1)), '')),
    `SchoolYear` = COALESCE(`SchoolYear`, IF(`TermName` LIKE '% AY %', NULLIF(TRIM(SUBSTRING_INDEX(`TermName`, ' AY ', -1)), ''), NULL))
WHERE `Semester` IS NULL OR `SchoolYear` IS NULL;

-- ----------------------------------------------------------------------------
-- 2. COLUMN TYPE, PRECISION & AUDIT TIMESTAMP IMPROVEMENTS
-- ----------------------------------------------------------------------------

-- Keep decimal precision on application.TotalScore (matches application_scorecards.WeightedScore)
ALTER TABLE `application`
    MODIFY COLUMN `TotalScore` DECIMAL(5,2) NOT NULL DEFAULT 0.00;

-- Prevent JSON truncation in application_form_documents.LayoutJson
ALTER TABLE `application_form_documents`
    MODIFY COLUMN `LayoutJson` TEXT DEFAULT NULL;

-- Align FileSize types across document upload tables
ALTER TABLE `renewal_submissions`
    MODIFY COLUMN `FileSize` BIGINT(20) UNSIGNED DEFAULT NULL;

ALTER TABLE `student_term_cor`
    MODIFY COLUMN `FileSize` BIGINT(20) UNSIGNED DEFAULT NULL;

-- Add CreatedAt / UpdatedAt audit columns to users
ALTER TABLE `users`
    ADD COLUMN IF NOT EXISTS `CreatedAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP(),
    ADD COLUMN IF NOT EXISTS `UpdatedAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP() ON UPDATE CURRENT_TIMESTAMP();

-- ----------------------------------------------------------------------------
-- 3. HIGH-IMPACT MISSING INDEXES
-- ----------------------------------------------------------------------------

-- audit_log (previously had ZERO secondary indexes)
ALTER TABLE `audit_log`
    ADD INDEX IF NOT EXISTS `idx_audit_action_date` (`ActionDate`),
    ADD INDEX IF NOT EXISTS `idx_audit_user_date` (`UserID`, `ActionDate`),
    ADD INDEX IF NOT EXISTS `idx_audit_action_performed` (`ActionPerformed`, `ActionDate`);

-- system_notifications & notifications
ALTER TABLE `system_notifications`
    ADD INDEX IF NOT EXISTS `idx_sys_notif_recipient_read` (`RecipientID`, `IsRead`, `DateCreated`);

ALTER TABLE `notifications`
    ADD INDEX IF NOT EXISTS `idx_notif_user_read` (`UserID`, `IsRead`, `CreatedAt`);

-- messages
ALTER TABLE `messages`
    ADD INDEX IF NOT EXISTS `idx_messages_receiver_read` (`ReceiverID`, `IsRead`),
    ADD INDEX IF NOT EXISTS `idx_messages_thread` (`SenderID`, `ReceiverID`, `CreatedAt`);

-- application
ALTER TABLE `application`
    ADD INDEX IF NOT EXISTS `idx_app_scholarship_status` (`ScholarshipID`, `Status`),
    ADD INDEX IF NOT EXISTS `idx_app_user_status` (`UserID`, `Status`),
    ADD INDEX IF NOT EXISTS `idx_app_term_status` (`TermID`, `Status`),
    ADD INDEX IF NOT EXISTS `idx_app_date_submitted` (`DateSubmitted`);

-- scholarship
ALTER TABLE `scholarship`
    ADD INDEX IF NOT EXISTS `idx_scholarship_status_deadline` (`Status`, `Deadline`);

-- users
ALTER TABLE `users`
    ADD INDEX IF NOT EXISTS `idx_users_program` (`ProgramID`),
    ADD INDEX IF NOT EXISTS `idx_users_student_id` (`StudentID_Num`),
    ADD INDEX IF NOT EXISTS `idx_users_google_id` (`GoogleID`),
    ADD INDEX IF NOT EXISTS `idx_users_reset_token` (`ResetToken`),
    ADD INDEX IF NOT EXISTS `idx_users_account_status` (`AccountStatus`),
    ADD INDEX IF NOT EXISTS `idx_users_provider_reviewer` (`ProviderAccessReviewedBy`);

-- submitted_document & user_vault (speeds up uploads/serve.php lookups & verification queues)
ALTER TABLE `submitted_document`
    ADD INDEX IF NOT EXISTS `idx_submitted_verification` (`VerificationStatus`),
    ADD INDEX IF NOT EXISTS `idx_submitted_filepath` (`FilePath`);

ALTER TABLE `user_vault`
    ADD INDEX IF NOT EXISTS `idx_vault_filepath` (`FilePath`);

-- scholar_renewals & related term/renewal tables
ALTER TABLE `scholar_renewals`
    ADD INDEX IF NOT EXISTS `idx_renewals_term_status` (`TermID`, `Status`),
    ADD INDEX IF NOT EXISTS `idx_renewals_user_status` (`UserID`, `Status`);

ALTER TABLE `academic_terms`
    ADD INDEX IF NOT EXISTS `idx_terms_started_by` (`StartedBy`),
    ADD INDEX IF NOT EXISTS `idx_terms_status` (`Status`);

ALTER TABLE `profile_change_requests`
    ADD INDEX IF NOT EXISTS `idx_profile_req_reviewer` (`ReviewedBy`);

ALTER TABLE `renewal_requirements`
    ADD INDEX IF NOT EXISTS `idx_renewal_req_creator` (`CreatedBy`);

ALTER TABLE `renewal_submissions`
    ADD INDEX IF NOT EXISTS `idx_renewal_sub_requirement` (`RequirementID`);

ALTER TABLE `scholar_term_benefits`
    ADD INDEX IF NOT EXISTS `idx_term_benefit_term` (`TermID`),
    ADD INDEX IF NOT EXISTS `idx_term_benefit_added_by` (`AddedBy`);

ALTER TABLE `semester_emails`
    ADD INDEX IF NOT EXISTS `idx_semester_email_renewal` (`RenewalID`);

ALTER TABLE `student_term_cor`
    ADD INDEX IF NOT EXISTS `idx_student_cor_reviewer` (`ReviewedBy`);

-- ----------------------------------------------------------------------------
-- 4. UNIQUE CONSTRAINTS (PREVENT DUPLICATE SUBMISSIONS / ANSWERS)
-- ----------------------------------------------------------------------------

ALTER TABLE `submitted_document`
    ADD UNIQUE INDEX IF NOT EXISTS `uq_submitted_app_req` (`ApplicationID`, `RequirementID`);

ALTER TABLE `application_custom_answers`
    ADD UNIQUE INDEX IF NOT EXISTS `uq_aca_app_field` (`ApplicationID`, `FieldID`);

ALTER TABLE `user_profile_answers`
    ADD UNIQUE INDEX IF NOT EXISTS `uq_upa_user_field` (`UserID`, `FieldID`);

ALTER TABLE `scholar_renewals`
    ADD UNIQUE INDEX IF NOT EXISTS `uq_renewal_app_term` (`ApplicationID`, `TermID`);

-- ----------------------------------------------------------------------------
-- 5. MISSING FOREIGN KEYS (REFERENTIAL INTEGRITY)
-- ----------------------------------------------------------------------------

ALTER TABLE `audit_log`
    ADD CONSTRAINT `fk_audit_log_user`
    FOREIGN KEY IF NOT EXISTS (`UserID`) REFERENCES `users` (`UserID`) ON DELETE SET NULL;

ALTER TABLE `application`
    ADD CONSTRAINT `fk_application_term`
    FOREIGN KEY IF NOT EXISTS (`TermID`) REFERENCES `academic_terms` (`TermID`) ON DELETE SET NULL;

ALTER TABLE `users`
    ADD CONSTRAINT `fk_users_program`
    FOREIGN KEY IF NOT EXISTS (`ProgramID`) REFERENCES `program` (`ProgramID`) ON DELETE SET NULL,
    ADD CONSTRAINT `fk_users_provider_reviewer`
    FOREIGN KEY IF NOT EXISTS (`ProviderAccessReviewedBy`) REFERENCES `users` (`UserID`) ON DELETE SET NULL;

ALTER TABLE `academic_terms`
    ADD CONSTRAINT `fk_terms_started_by`
    FOREIGN KEY IF NOT EXISTS (`StartedBy`) REFERENCES `users` (`UserID`) ON DELETE SET NULL;

ALTER TABLE `system_notifications`
    ADD CONSTRAINT `fk_sys_notif_recipient`
    FOREIGN KEY IF NOT EXISTS (`RecipientID`) REFERENCES `users` (`UserID`) ON DELETE CASCADE;

ALTER TABLE `profile_change_requests`
    ADD CONSTRAINT `fk_profile_req_reviewer`
    FOREIGN KEY IF NOT EXISTS (`ReviewedBy`) REFERENCES `users` (`UserID`) ON DELETE SET NULL;

ALTER TABLE `scholar_renewals`
    ADD CONSTRAINT `fk_renewal_application`
    FOREIGN KEY IF NOT EXISTS (`ApplicationID`) REFERENCES `application` (`ApplicationID`) ON DELETE CASCADE,
    ADD CONSTRAINT `fk_renewal_user`
    FOREIGN KEY IF NOT EXISTS (`UserID`) REFERENCES `users` (`UserID`) ON DELETE CASCADE,
    ADD CONSTRAINT `fk_renewal_term`
    FOREIGN KEY IF NOT EXISTS (`TermID`) REFERENCES `academic_terms` (`TermID`) ON DELETE RESTRICT;

ALTER TABLE `renewal_requirements`
    ADD CONSTRAINT `fk_renewal_req_term`
    FOREIGN KEY IF NOT EXISTS (`TermID`) REFERENCES `academic_terms` (`TermID`) ON DELETE SET NULL,
    ADD CONSTRAINT `fk_renewal_req_scholarship`
    FOREIGN KEY IF NOT EXISTS (`ScholarshipID`) REFERENCES `scholarship` (`ScholarshipID`) ON DELETE CASCADE,
    ADD CONSTRAINT `fk_renewal_req_creator`
    FOREIGN KEY IF NOT EXISTS (`CreatedBy`) REFERENCES `users` (`UserID`) ON DELETE SET NULL;

ALTER TABLE `renewal_submissions`
    ADD CONSTRAINT `fk_renewal_sub_renewal`
    FOREIGN KEY IF NOT EXISTS (`RenewalID`) REFERENCES `scholar_renewals` (`RenewalID`) ON DELETE CASCADE,
    ADD CONSTRAINT `fk_renewal_sub_requirement`
    FOREIGN KEY IF NOT EXISTS (`RequirementID`) REFERENCES `renewal_requirements` (`RequirementID`) ON DELETE CASCADE;

ALTER TABLE `scholar_term_benefits`
    ADD CONSTRAINT `fk_term_benefit_application`
    FOREIGN KEY IF NOT EXISTS (`ApplicationID`) REFERENCES `application` (`ApplicationID`) ON DELETE RESTRICT,
    ADD CONSTRAINT `fk_term_benefit_term`
    FOREIGN KEY IF NOT EXISTS (`TermID`) REFERENCES `academic_terms` (`TermID`) ON DELETE RESTRICT,
    ADD CONSTRAINT `fk_term_benefit_added_by`
    FOREIGN KEY IF NOT EXISTS (`AddedBy`) REFERENCES `users` (`UserID`) ON DELETE SET NULL;

ALTER TABLE `semester_emails`
    ADD CONSTRAINT `fk_semester_email_term`
    FOREIGN KEY IF NOT EXISTS (`TermID`) REFERENCES `academic_terms` (`TermID`) ON DELETE CASCADE,
    ADD CONSTRAINT `fk_semester_email_renewal`
    FOREIGN KEY IF NOT EXISTS (`RenewalID`) REFERENCES `scholar_renewals` (`RenewalID`) ON DELETE CASCADE;

ALTER TABLE `student_term_cor`
    ADD CONSTRAINT `fk_student_cor_user`
    FOREIGN KEY IF NOT EXISTS (`UserID`) REFERENCES `users` (`UserID`) ON DELETE CASCADE,
    ADD CONSTRAINT `fk_student_cor_term`
    FOREIGN KEY IF NOT EXISTS (`TermID`) REFERENCES `academic_terms` (`TermID`) ON DELETE RESTRICT,
    ADD CONSTRAINT `fk_student_cor_reviewer`
    FOREIGN KEY IF NOT EXISTS (`ReviewedBy`) REFERENCES `users` (`UserID`) ON DELETE SET NULL;

ALTER TABLE `submitted_document_versions`
    ADD CONSTRAINT `fk_doc_version_submitted_doc`
    FOREIGN KEY IF NOT EXISTS (`SubmittedDocID`) REFERENCES `submitted_document` (`SubmittedDocID`) ON DELETE SET NULL;

ALTER TABLE `privacy_retention_cases`
    ADD CONSTRAINT `fk_retention_case_policy`
    FOREIGN KEY IF NOT EXISTS (`PolicyKey`) REFERENCES `privacy_retention_policies` (`PolicyKey`) ON DELETE RESTRICT;

-- ----------------------------------------------------------------------------
-- 6. PROTECT SCHOLARSHIPS & FINANCIAL DISBURSEMENT RECORDS FROM CASCADE WIPES
-- ----------------------------------------------------------------------------

-- Deleting a program should detach scholarships (SET NULL), never wipe them and all applications
ALTER TABLE `scholarship`
    DROP FOREIGN KEY IF EXISTS `scholarship_ibfk_1`;

ALTER TABLE `scholarship`
    ADD CONSTRAINT `scholarship_ibfk_1`
    FOREIGN KEY IF NOT EXISTS (`ProgramID`) REFERENCES `program` (`ProgramID`) ON DELETE SET NULL;

-- Financial benefit accounts & disbursement receipts must never be silently cascade-deleted
ALTER TABLE `benefit_releases`
    DROP FOREIGN KEY IF EXISTS `fk_benefit_release_account`,
    DROP FOREIGN KEY IF EXISTS `fk_benefit_release_application`;

ALTER TABLE `benefit_releases`
    ADD CONSTRAINT `fk_benefit_release_account`
    FOREIGN KEY IF NOT EXISTS (`BenefitAccountID`) REFERENCES `scholar_benefit_accounts` (`BenefitAccountID`) ON DELETE RESTRICT,
    ADD CONSTRAINT `fk_benefit_release_application`
    FOREIGN KEY IF NOT EXISTS (`ApplicationID`) REFERENCES `application` (`ApplicationID`) ON DELETE RESTRICT;

ALTER TABLE `scholar_benefit_accounts`
    DROP FOREIGN KEY IF EXISTS `fk_benefit_account_application`;

ALTER TABLE `scholar_benefit_accounts`
    ADD CONSTRAINT `fk_benefit_account_application`
    FOREIGN KEY IF NOT EXISTS (`ApplicationID`) REFERENCES `application` (`ApplicationID`) ON DELETE RESTRICT;
