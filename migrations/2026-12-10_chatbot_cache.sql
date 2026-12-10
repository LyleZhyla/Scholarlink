-- Shared AI response cache & pre-seeded FAQ knowledge store for ISKO Chatbot.
-- Repeated general questions across students/users are served from MariaDB with 0 Gemini API calls.

CREATE TABLE IF NOT EXISTS `chatbot_response_cache` (
  `CacheID` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `RoleScope` varchar(30) NOT NULL,
  `NormalizedQuestion` varchar(500) NOT NULL,
  `QuestionHash` char(64) NOT NULL,
  `SampleQuestion` varchar(500) NOT NULL,
  `ResponseText` text NOT NULL,
  `Source` enum('FAQ','AI_Cache') NOT NULL DEFAULT 'AI_Cache',
  `HitCount` int(10) unsigned NOT NULL DEFAULT 0,
  `LastHitAt` datetime DEFAULT NULL,
  `CreatedAt` datetime NOT NULL DEFAULT current_timestamp(),
  `UpdatedAt` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `ExpiresAt` datetime DEFAULT NULL,
  PRIMARY KEY (`CacheID`),
  UNIQUE KEY `uq_chat_cache_role_hash` (`RoleScope`, `QuestionHash`),
  KEY `idx_chat_cache_role_expires` (`RoleScope`, `ExpiresAt`),
  KEY `idx_chat_cache_hits` (`HitCount`, `LastHitAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Pre-seeded ScholarLink FAQs (Source='FAQ', ExpiresAt=NULL so they never expire).
-- QuestionHash = SHA2(NormalizedQuestion, 256) matching chatbotNormalizeQuestion().
INSERT INTO `chatbot_response_cache`
  (`RoleScope`, `NormalizedQuestion`, `QuestionHash`, `SampleQuestion`, `ResponseText`, `Source`, `ExpiresAt`)
VALUES
-- ===================== STUDENT FAQS =====================
(
  'Student',
  'how do i apply for a scholarship give me the steps',
  SHA2('how do i apply for a scholarship give me the steps', 256),
  'How do I apply for a scholarship? Please give me the steps.',
  'Here is the step-by-step way to apply for a scholarship in ScholarLink:\n\n1. **Check Matched Scholarships:** Open the Scholarships page to browse active programs that fit your course, year level, and GWA.\n2. **Upload Your Documents:** Store your common files (Student ID, Report of Grades, COR, Certificate of Indigency) in your Document Vault so you can reuse them easily.\n3. **Submit Your Application:** Click Apply on your chosen scholarship, answer any custom form questions, attach the required documents, and submit before the deadline.\n4. **Track Your Status:** Monitor verification, review, waitlist, or approval updates in My Applications.\n\n[GOTO:student/programs.php] [GOTO:student/vault.php] [GOTO:student/applications.php]',
  'FAQ',
  NULL
),
(
  'Student',
  'what general documents are required to apply for scholarships',
  SHA2('what general documents are required to apply for scholarships', 256),
  'What general documents are required to apply for scholarships?',
  'Most TAU scholarships ask for these standard documents (exact requirements vary per program):\n\n- **TAU Student ID** (valid for the current academic year)\n- **Certificate of Registration (COR)** for the current semester\n- **Certified True Copy of Grades / Report of Grades** from the previous semester\n- **Certificate of Good Moral Character**\n- **Certificate of Indigency / Proof of Family Income** (for need-based grants)\n\nUpload your files as clear PDF, JPG, or PNG copies in your Document Vault or Requirements page so they are ready whenever you apply.\n\n[GOTO:student/vault.php] [GOTO:student/requirements.php]',
  'FAQ',
  NULL
),
(
  'Student',
  'what is the minimum gwa or eligibility requirement for scholarships',
  SHA2('what is the minimum gwa or eligibility requirement for scholarships', 256),
  'What is the minimum GWA or eligibility requirement for scholarships?',
  'Eligibility depends on each scholarship program:\n\n- **Minimum GWA:** Academic scholarships usually require a stronger GWA (lower numerical value in the Philippine 1.00-5.00 grading scale, e.g., 1.75 or 2.00), while need-based or special grants may accept up to 2.50-3.00.\n- **Course & Year Level:** Some grants are open to all TAU courses and year levels, while sponsor-specific grants target selected programs.\n- **Active Enrollment:** You must be officially enrolled for the current semester with complete verified documents.\n\nOpen the Scholarships page to see each grant''s exact GWA cutoff and eligibility rules.\n\n[GOTO:student/programs.php]',
  'FAQ',
  NULL
),
(
  'Student',
  'how do i submit an appeal if my application was rejected',
  SHA2('how do i submit an appeal if my application was rejected', 256),
  'How do I submit an appeal if my application was rejected?',
  'If your application was **Rejected**, you can request a reconsideration through the Appeals workflow within the scholarship''s appeal window:\n\n1. Open **My Applications** and find the rejected application.\n2. Click **Open Appeal Form** (or **View Details** to see the appeal button and deadline).\n3. Write a clear explanation of why you deserve reconsideration and attach any supporting proof (updated grades, corrected certificate, or endorsement letter).\n4. Submit your appeal and track its review decision from the Scholarship Office.\n\n[GOTO:student/applications.php]',
  'FAQ',
  NULL
),
(
  'Student',
  'what happens if a scholarship is full how does the waitlist work',
  SHA2('what happens if a scholarship is full how does the waitlist work', 256),
  'What happens if a scholarship is full? How does the waitlist work?',
  'When all slots for a scholarship are already filled, qualified applicants are placed on the **Ranked Waitlist** instead of being immediately rejected:\n\n- **Automatic Ranking:** Waitlisted students are ranked based on evaluation score, GWA, and submission timestamp.\n- **Slot Offers:** If an approved scholar withdraws, does not renew, or vacates a slot, the Scholarship Office offers the open slot to the next highest-ranked waitlisted student.\n- **Notifications:** You will receive a portal notification and status update (`Waitlist Offered`) when a slot opens for you.\n\nYou can check your live status and waitlist rank anytime in **My Applications**.\n\n[GOTO:student/applications.php]',
  'FAQ',
  NULL
),
(
  'Student',
  'how do i renew my scholarship for the next semester',
  SHA2('how do i renew my scholarship for the next semester', 256),
  'How do I renew my scholarship for the next semester?',
  'Approved scholars must complete **Semester Renewal** when a new academic term opens:\n\n1. Wait for the Scholarship Office announcement or notification that the new semester renewal window is open.\n2. Upload your updated **Certificate of Registration (COR)** and latest **Report of Grades** before the renewal deadline.\n3. Ensure you still meet the program''s retention GWA and unit-load requirements.\n4. Track your renewal verification in **My Applications** and **Notifications**.\n\n[GOTO:student/applications.php] [GOTO:student/notifications.php]',
  'FAQ',
  NULL
),
(
  'Student',
  'how do i check my scholarship benefits and disbursement releases',
  SHA2('how do i check my scholarship benefits and disbursement releases', 256),
  'How do I check my scholarship benefits and disbursement releases?',
  'Once your scholarship application is **Approved**, you can track all allowances, tuition credits, and release receipts on the **Benefits** page:\n\n- View your registered payout / benefit account details.\n- Check released amounts, release periods, payment dates, and reference numbers.\n- Download or view acknowledgement receipts posted by the Scholarship Office or sponsor.\n\n[GOTO:student/benefits.php]',
  'FAQ',
  NULL
),
(
  'Student',
  'what is the document vault and how do i use it',
  SHA2('what is the document vault and how do i use it', 256),
  'What is the Document Vault and how do I use it?',
  'The **Document Vault** is your personal secure storage folder in ScholarLink:\n\n- Upload commonly needed files once (Student ID, COR, Report of Grades, Good Moral, Indigency).\n- Every uploaded file is scanned for security and stored privately for your account.\n- Reuse your vault documents across multiple scholarship applications without re-uploading every time.\n\n[GOTO:student/vault.php]',
  'FAQ',
  NULL
),
(
  'Student',
  'can i apply for more than one scholarship at the same time',
  SHA2('can i apply for more than one scholarship at the same time', 256),
  'Can I apply for more than one scholarship at the same time?',
  'You can browse and apply to multiple eligible scholarships, subject to **TAU OSSD & sponsor dual-scholarship rules**:\n\n- Government-funded grants (such as UniFAST / TES / CHED) generally do not allow holding two full government scholarships at the same time.\n- Some private or merit grants may allow stacking with tuition-only discounts, depending on the sponsor''s policy.\n- If you are approved for conflicting grants, the Scholarship Office will ask you to choose one so another student on the waitlist can receive the vacated slot.\n\n[GOTO:student/programs.php] [GOTO:student/applications.php]',
  'FAQ',
  NULL
),
(
  'Student',
  'how do i fix or resubmit an application marked for resubmission',
  SHA2('how do i fix or resubmit an application marked for resubmission', 256),
  'How do I fix or resubmit an application marked For Resubmission?',
  'If an evaluator marks your application **For Resubmission**, follow these steps right away:\n\n1. Open **My Applications** and click **View Details** on the flagged application.\n2. Read the evaluator''s remark explaining which document or field needs correction.\n3. Upload the corrected, clear file in **Requirements** or update your application details.\n4. Save and resubmit so the Scholarship Office can re-verify your application.\n\n[GOTO:student/applications.php] [GOTO:student/requirements.php]',
  'FAQ',
  NULL
),
(
  'Student',
  'how is my personal data protected in scholarlink',
  SHA2('how is my personal data protected in scholarlink', 256),
  'How is my personal data protected in ScholarLink?',
  'ScholarLink follows the **Philippine Data Privacy Act (RA 10173)**:\n\n- Your uploaded documents are kept behind authenticated access controls and scanned on upload.\n- Only authorized TAU OSSD staff and the specific scholarship provider you applied to can view your application files.\n- You can review your privacy consents or submit data access/correction requests anytime from **Privacy Requests**.\n\n[GOTO:student/privacy_requests.php]',
  'FAQ',
  NULL
),

-- ===================== GUEST FAQS =====================
(
  'Guest',
  'what is scholarlink and what scholarships are offered at tau',
  SHA2('what is scholarlink and what scholarships are offered at tau', 256),
  'What is ScholarLink and what scholarships are offered at TAU?',
  '**ScholarLink** is the official Tarlac Agricultural University (TAU) scholarship portal managed with the Office of Student Services and Development (OSSD).\n\nStudents can discover and apply online for:\n- **Academic & Merit Scholarships** (Dean''s / University Scholars, Entrance Grants)\n- **Government Grants** (CHED, UniFAST / TES, LGU & Congressional grants)\n- **Private & Institutional Sponsors** (foundations, corporate partners, alumni, and athletic/cultural/ROTC grants)\n\nBrowse open programs on the home page or sign in to see programs matched to your course and GWA.\n\n[GOTO:index.php] [GOTO:student_login.php]',
  'FAQ',
  NULL
),
(
  'Guest',
  'how can a new student register an account',
  SHA2('how can a new student register an account', 256),
  'How can a new student register an account?',
  'Creating your ScholarLink student account takes just a few minutes:\n\n1. Open the **Sign In / Register** page.\n2. Click **Create Account** (or sign in using your Google account).\n3. Enter your TAU Student ID, full name, course/program, year level, GWA, and active email address.\n4. Verify your account and sign in to upload documents and start applying for scholarships.\n\n[GOTO:student_login.php]',
  'FAQ',
  NULL
),
(
  'Guest',
  'what general documents are required to apply for scholarships',
  SHA2('what general documents are required to apply for scholarships', 256),
  'What general documents are required to apply for scholarships?',
  'Prepare clear digital copies (PDF, JPG, or PNG) of these common TAU scholarship requirements:\n\n- **TAU Student ID**\n- **Certificate of Registration (COR)** for the current semester\n- **Report of Grades / Certified True Copy of Grades**\n- **Certificate of Good Moral Character**\n- **Certificate of Indigency / Proof of Income** (for need-based scholarships)\n\nSign in to your student account to upload these into your Document Vault and see exact per-scholarship checklists.\n\n[GOTO:student_login.php]',
  'FAQ',
  NULL
),
(
  'Guest',
  'how do i apply for a scholarship at tau',
  SHA2('how do i apply for a scholarship at tau', 256),
  'How do I apply for a scholarship at TAU?',
  'To apply for a TAU scholarship through ScholarLink:\n\n1. **Register or Sign In** using your student account.\n2. **Complete Your Profile** with your current course, year level, and GWA.\n3. **Upload Required Documents** in your Document Vault.\n4. **Choose a Matching Scholarship** and submit your online application before the deadline.\n\n[GOTO:student_login.php] [GOTO:index.php]',
  'FAQ',
  NULL
),
(
  'Guest',
  'who is eligible to apply for tau scholarships',
  SHA2('who is eligible to apply for tau scholarships', 256),
  'Who is eligible to apply for TAU scholarships?',
  'Eligibility varies by scholarship, but generally applicants must be:\n\n- Officially enrolled (or admitted) students of **Tarlac Agricultural University (TAU)**.\n- Meeting the scholarship''s **Minimum GWA**, course/program, and year-level criteria.\n- Able to submit the required supporting documents before the posted deadline.\n\nCreate an account or sign in so ScholarLink can automatically match you with scholarships you qualify for.\n\n[GOTO:student_login.php]',
  'FAQ',
  NULL
),
(
  'Guest',
  'how do i reset my scholarlink password',
  SHA2('how do i reset my scholarlink password', 256),
  'How do I reset my ScholarLink password?',
  'If you forgot your password:\n\n1. Go to the **Sign In** page and click **Forgot Password**.\n2. Enter the email address registered to your ScholarLink account.\n3. Check your email inbox (and spam folder) for the reset code, then set a new strong password.\n\n[GOTO:student_login.php]',
  'FAQ',
  NULL
),

-- ===================== INTERNAL ADMIN FAQS =====================
(
  'Internal_Admin',
  'how do i review and shortlist pending student applications',
  SHA2('how do i review and shortlist pending student applications', 256),
  'How do I review and shortlist pending student applications?',
  'To review and shortlist pending applications:\n\n1. Open the **Masterlist (Manage Applications)** page.\n2. Filter by scholarship program or `Pending` / `Submitted` / `Under Review` status.\n3. Open an applicant in the **Evaluation Center** to inspect uploaded documents, rubric scores, and AI review notes.\n4. Verify documents, move qualified applicants to **Shortlisted** or **Approved** (if slots are full, the system automatically places them on the ranked **Waitlist**), or request resubmission with clear remarks.\n\n[GOTO:internal_admin/manage_applications.php]',
  'FAQ',
  NULL
),
(
  'Internal_Admin',
  'where can i export annex 1 and sponsor reports',
  SHA2('where can i export annex 1 and sponsor reports', 256),
  'Where can I export Annex 1 and sponsor reports?',
  'Open the **Reports** page to generate and export official OSSD documents:\n\n- **CHED Annex 1** grant masterlist (Excel / `.xlsx`)\n- **Scholars per Scholarship**, **All Scholars**, **All Applicants**, and **Available Scholarships** previews\n- One-click **PDF** and **Excel** exports filtered by active academic term and program.\n\n[GOTO:internal_admin/reports.php]',
  'FAQ',
  NULL
),
(
  'Internal_Admin',
  'show me how to reply to student messages in my inbox',
  SHA2('show me how to reply to student messages in my inbox', 256),
  'Show me how to reply to student messages in my inbox.',
  'You can answer student inquiries in two ways:\n\n1. Open the full **Student Messages (Inbox)** page to view all threads, unread badges, and conversation history.\n2. Use the floating **Live Chat Head** button in the bottom-right corner for quick replies while working on other pages.\n\nWhen you message a student, ISKO automatically pauses for 30 minutes so you can speak with the student directly.\n\n[GOTO:internal_admin/messages.php]',
  'FAQ',
  NULL
),
(
  'Internal_Admin',
  'how do i review student appeals and promote waitlisted applicants',
  SHA2('how do i review student appeals and promote waitlisted applicants', 256),
  'How do I review student appeals and promote waitlisted applicants?',
  'To manage appeals and waitlisted slots:\n\n- **Appeals:** Open the **Appeals** page to read student reconsideration explanations, inspect attached proof, and either Uphold (re-open/approve) or Deny the appeal with a decision note.\n- **Waitlist:** Open **Masterlist (Manage Applications)** -> **Waitlist** tab to see ranked applicants and offer vacated slots to the next top-ranked candidate.\n\n[GOTO:internal_admin/appeals.php] [GOTO:internal_admin/manage_applications.php]',
  'FAQ',
  NULL
),
(
  'Internal_Admin',
  'how do i verify semester renewal cor submissions',
  SHA2('how do i verify semester renewal cor submissions', 256),
  'How do I verify semester renewal COR submissions?',
  'Open the **Renewals** page to review continuing scholars for the active academic term:\n\n1. Check each scholar''s submitted COR and grade requirement.\n2. Approve compliant scholars to maintain their active grant status.\n3. Flag missing or non-compliant renewals so vacated slots can be reassigned to the waitlist.\n\n[GOTO:internal_admin/manage_renewals.php]',
  'FAQ',
  NULL
),

-- ===================== EXTERNAL ADMIN FAQS =====================
(
  'External_Admin',
  'how do i evaluate and score applicants under my grant',
  SHA2('how do i evaluate and score applicants under my grant', 256),
  'How do I evaluate and score applicants under my grant?',
  'To evaluate applicants for your sponsored scholarships:\n\n1. Open **Score Applicants** or the **Masterlist (Evaluation Center)**.\n2. Review each student''s verified documents, GWA, and custom application answers.\n3. Enter rubric scores and comments; ScholarLink automatically calculates the weighted total score and updates rankings.\n\n[GOTO:external_admin/score.php] [GOTO:external_admin/manage_applications.php]',
  'FAQ',
  NULL
),
(
  'External_Admin',
  'how do i verify student document uploads',
  SHA2('how do i verify student document uploads', 256),
  'How do I verify student document uploads?',
  'Open **Verify Documents** to inspect files uploaded to your scholarship programs:\n\n- Preview PDF/image submissions securely inside the portal.\n- Mark valid documents as **Verified**, or mark unclear/incomplete files as **Rejected / For Resubmission** with a note so the student knows what to re-upload.\n\n[GOTO:external_admin/verify.php]',
  'FAQ',
  NULL
),
(
  'External_Admin',
  'how do i create and customize a scholarship program',
  SHA2('how do i create and customize a scholarship program', 256),
  'How do I create and customize a scholarship program?',
  'Open **Scholarships** to launch or update your grant programs:\n\n- Set the program title, description, slot limit, minimum GWA, target courses/year levels, and application deadline.\n- Configure required documents, custom application form fields, and scoring criteria.\n\n[GOTO:external_admin/scholarships.php]',
  'FAQ',
  NULL
),
(
  'External_Admin',
  'how do i review appeals and manage my scholarship waitlist',
  SHA2('how do i review appeals and manage my scholarship waitlist', 256),
  'How do I review appeals and manage my scholarship waitlist?',
  'Use these two pages for your own sponsored programs:\n\n- **Appeals:** Review reconsideration requests submitted by rejected applicants and record your decision.\n- **Masterlist:** View your ranked waitlist and offer slots whenever an approved scholar withdraws.\n\n[GOTO:external_admin/appeals.php] [GOTO:external_admin/manage_applications.php]',
  'FAQ',
  NULL
),

-- ===================== SUPER ADMIN FAQS =====================
(
  'Super_Admin',
  'where can i track administrative actions and filter audit logs',
  SHA2('where can i track administrative actions and filter audit logs', 256),
  'Where can I track administrative actions and filter audit logs?',
  'Open **Audit Logs** to inspect every recorded login, approval, override, backup, and configuration change across ScholarLink:\n\n- Unlock logs with your Super Admin password gate when prompted.\n- Filter by user, role, action type, date range, or IP address.\n\n[GOTO:super_admin/logs.php]',
  'FAQ',
  NULL
),
(
  'Super_Admin',
  'how do i change session timeouts and strict password policies',
  SHA2('how do i change session timeouts and strict password policies', 256),
  'How do I change session timeouts and strict password policies?',
  'Open **Security** to configure system-wide protection rules:\n\n- Adjust idle session timeout and maximum login duration.\n- Configure password complexity rules, lockout thresholds, and Two-Factor Authentication (2FA) enforcement.\n\n[GOTO:super_admin/security.php]',
  'FAQ',
  NULL
),
(
  'Super_Admin',
  'how do i manage database backups and restore points',
  SHA2('how do i manage database backups and restore points', 256),
  'How do I manage database backups and restore points?',
  'Open **Database and Backups** to run encrypted backups, verify checksums, and execute restoration drills:\n\n- Trigger on-demand backups or review scheduled automated backups.\n- Test restore points safely in an isolated drill database without touching live student data.\n\n[GOTO:super_admin/database.php]',
  'FAQ',
  NULL
),
(
  'Super_Admin',
  'how do i review student profile change requests and appeals',
  SHA2('how do i review student profile change requests and appeals', 256),
  'How do I review student profile change requests and appeals?',
  'You can review pending student requests from these two queues:\n\n- **Profile Requests:** Approve or reject student requests to update locked academic/profile fields (course, year level, GWA, student ID).\n- **Appeals:** Oversee reconsideration appeals across all TAU scholarships.\n\n[GOTO:super_admin/profile_requests.php] [GOTO:super_admin/appeals.php]',
  'FAQ',
  NULL
)
ON DUPLICATE KEY UPDATE
  `SampleQuestion` = VALUES(`SampleQuestion`),
  `ResponseText`   = VALUES(`ResponseText`),
  `Source`         = 'FAQ',
  `ExpiresAt`      = NULL;
