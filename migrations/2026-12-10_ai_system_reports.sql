-- Persisted Executive AI System Analysis snapshots for Super Admin dashboard.
-- Lets Super Admins reload the latest report and browse history with 0 Gemini API calls,
-- and export any snapshot as an official TAU Executive PDF briefing.

CREATE TABLE IF NOT EXISTS `ai_system_reports` (
  `ReportID` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `HealthStatus` varchar(60) NOT NULL DEFAULT 'Healthy',
  `MetricsJson` text NOT NULL,
  `ReportText` mediumtext NOT NULL,
  `GeneratedBy` int(11) DEFAULT NULL,
  `CreatedAt` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`ReportID`),
  KEY `idx_ai_reports_created` (`CreatedAt`),
  KEY `fk_ai_reports_user` (`GeneratedBy`),
  CONSTRAINT `fk_ai_reports_user` FOREIGN KEY (`GeneratedBy`) REFERENCES `users` (`UserID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
