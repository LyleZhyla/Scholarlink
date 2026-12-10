<?php
/**
 * Seeds realistic demo rows into `application_appeals` and `application_waitlist`
 * using real existing applications, students, and scholarships in scholarlink_db.
 *
 * CLI only:
 *   Linux:   /opt/lampp/bin/php tools/seed_demo_appeals_waitlist.php
 *   Windows: C:\xampp\php\php tools\seed_demo_appeals_waitlist.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI only.');
}

require __DIR__ . '/../includes/db_connect.php';
require_once __DIR__ . '/../includes/waitlist.php';

$pdo->beginTransaction();

try {
    $trackDemo = $pdo->prepare('INSERT IGNORE INTO demo_data_rows (TableName, RowID) VALUES (?, ?)');
    $saveSlot  = $pdo->prepare('INSERT IGNORE INTO demo_scholarship_slots (ScholarshipID, OriginalSlots) SELECT ScholarshipID, NumberOfSlots FROM scholarship WHERE ScholarshipID = ?');

    // Resolve admin IDs
    $internalAdmin = (int) ($pdo->query("SELECT UserID FROM users WHERE Role = 'Internal_Admin' AND AccountStatus = 'Active' ORDER BY UserID LIMIT 1")->fetchColumn() ?: 1);
    $superAdmin    = (int) ($pdo->query("SELECT UserID FROM users WHERE Role = 'Super_Admin' AND AccountStatus = 'Active' ORDER BY UserID LIMIT 1")->fetchColumn() ?: 1);

    // =========================================================================
    // 1. SEED REALISTIC APPEALS (6 applications across Internal & External)
    // =========================================================================
    $appealBlueprints = [
        [
            'scholarship_id' => 1, // Academic Scholars - Full (Internal)
            'status'         => 'Submitted',
            'reason'         => "Good day OSSD Committee. My application was initially rejected due to an incomplete grade entry on my first upload, which occurred while the Registrar was still finalizing my Physics laboratory grade. My official Report of Grades now reflects a verified GWA of 1.18 with no dropped or conditional marks across 21 enrolled units. I respectfully request reconsideration for the Academic Scholars - Full grant.",
            'comments'       => null,
            'resolution'     => null,
            'days_ago'       => 1,
        ],
        [
            'scholarship_id' => 2, // Academic Scholars - Partial (Internal)
            'status'         => 'Under Review',
            'reason'         => "I am writing to appeal the rejection of my Academic Scholars - Partial application. My previous semester had an INC mark that was already completed within the university grace period, bringing my official GWA to 1.45. I have consistently maintained regular load status and need this support to cover my laboratory and registration expenses this term.",
            'comments'       => "Verified updated Registrar certification showing INC completion; forwarding to OSSD scholarship committee for final confirmation.",
            'resolution'     => null,
            'days_ago'       => 3,
        ],
        [
            'scholarship_id' => 3, // Athletes Regular Training Allowance (Internal)
            'status'         => 'Approved',
            'reason'         => "My application for the Athletes Regular Training Allowance was declined because my varsity endorsement letter did not carry the Sports Development Office stamp on the initial scan. I have since obtained the signed and sealed certification confirming my active participation in SCUAA Region III athletics training.",
            'comments'       => "Confirmed active varsity roster status directly with the Sports Development Coordinator.",
            'resolution'     => "Appeal approved. Application returned to Under Review for final allowance awarding.",
            'days_ago'       => 5,
        ],
        [
            'scholarship_id' => 8, // Tulong Dunong Program (Internal)
            'status'         => 'Denied',
            'reason'         => "I respectfully ask the committee to reconsider my Tulong Dunong Program application. Although my family's latest Certificate of Indigency was dated last year, our household income has remained below the threshold since my father stopped seasonal farm work due to medical recovery.",
            'comments'       => "Reviewed household income records and cross-checked active scholarship holdings.",
            'resolution'     => "Appeal denied. Applicant currently holds an active non-dual government grant for the same academic term.",
            'days_ago'       => 6,
        ],
        [
            'scholarship_id' => 9, // City of Tarlac Integrated Scholarship (External)
            'status'         => 'Submitted',
            'reason'         => "Dear Tarlac City LGU Scholarship Committee, I am requesting a reconsideration of my application. Our Barangay Residency Certificate initially listed our old purok number prior to the barangay re-zoning, which caused a mismatch with my ID address. I have resided in Tarlac City for 16 years and am currently a 3rd-year BS Agriculture student in good academic standing.",
            'comments'       => null,
            'resolution'     => null,
            'days_ago'       => 2,
        ],
        [
            'scholarship_id' => 11, // DOST Scholarships (External)
            'status'         => 'Under Review',
            'reason'         => "I am submitting this formal appeal regarding my DOST scholarship evaluation. My uploaded Certificate of Registration appeared cropped on the bottom unit-count summary during scanning. I am enrolled in 22 units under an accredited STEM program with a GWA of 1.35 and respectfully ask for re-evaluation.",
            'comments'       => "Checked STEM program accreditation and requested registrar confirmation of full 22-unit load.",
            'resolution'     => null,
            'days_ago'       => 2,
        ],
    ];

    $pickRejected = $pdo->prepare("
        SELECT a.ApplicationID, a.UserID, s.CreatedBy
        FROM application a
        JOIN scholarship s ON s.ScholarshipID = a.ScholarshipID
        LEFT JOIN application_appeals ap ON ap.ApplicationID = a.ApplicationID
        WHERE a.ScholarshipID = ? AND a.Status = 'Rejected' AND ap.AppealID IS NULL
        ORDER BY a.ApplicationID ASC
        LIMIT 1
    ");
    $insertAppeal = $pdo->prepare("
        INSERT INTO application_appeals
            (ApplicationID, ApplicantID, AppealReason, Status, Deadline, SubmittedAt, ReviewedBy, ReviewerComments, FinalResolution, ResolvedAt)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");

    $appealsAdded = 0;
    foreach ($appealBlueprints as $bp) {
        $pickRejected->execute([$bp['scholarship_id']]);
        $app = $pickRejected->fetch(PDO::FETCH_ASSOC);
        if (!$app) continue;

        $appId = (int) $app['ApplicationID'];
        $studentId = (int) $app['UserID'];
        $reviewerId = null;
        if ($bp['status'] !== 'Submitted') {
            $creatorId = (int) ($app['CreatedBy'] ?: $internalAdmin);
            $reviewerId = $creatorId ?: $superAdmin;
        }

        $submittedAt = date('Y-m-d H:i:s', strtotime("-{$bp['days_ago']} days"));
        $deadline    = date('Y-m-d H:i:s', strtotime('+' . (7 - min(5, $bp['days_ago'])) . ' days'));
        $resolvedAt  = in_array($bp['status'], ['Approved', 'Denied'], true)
            ? date('Y-m-d H:i:s', strtotime('-' . max(1, $bp['days_ago'] - 1) . ' days'))
            : null;

        // Set realistic AppealDeadline / Status on application
        if ($bp['status'] === 'Approved') {
            $pdo->prepare("UPDATE application SET Status = 'Under Review', DecisionAt = NULL, AppealDeadline = NULL, LastSavedAt = NOW() WHERE ApplicationID = ?")
                ->execute([$appId]);
        } else {
            $pdo->prepare("UPDATE application SET AppealDeadline = ?, DecisionAt = COALESCE(DecisionAt, DATE_SUB(?, INTERVAL 1 DAY)) WHERE ApplicationID = ?")
                ->execute([$deadline, $submittedAt, $appId]);
        }

        $insertAppeal->execute([
            $appId,
            $studentId,
            $bp['reason'],
            $bp['status'],
            $deadline,
            $submittedAt,
            $reviewerId,
            $bp['comments'],
            $bp['resolution'],
            $resolvedAt,
        ]);
        $appealId = (int) $pdo->lastInsertId();
        $trackDemo->execute(['application_appeals', $appealId]);
        $appealsAdded++;
    }

    // =========================================================================
    // 2. SEED REALISTIC RANKED WAITLIST (10 entries across 4 scholarships)
    // =========================================================================
    $waitlistPlans = [
        // Full (5/5) -> 3 Waiting (#1, #2, #3)
        ['scholarship_id' => 1,  'target_slots' => 5, 'entries' => [
            ['score' => 94.50, 'status' => 'Waiting'],
            ['score' => 91.25, 'status' => 'Waiting'],
            ['score' => 88.75, 'status' => 'Waiting'],
        ]],
        // 1 vacancy (6/7) -> #1 Offered ("Approve Promotion" button ready!), #2 & #3 Waiting
        ['scholarship_id' => 2,  'target_slots' => 7, 'entries' => [
            ['score' => 93.80, 'status' => 'Offered'],
            ['score' => 90.40, 'status' => 'Waiting'],
            ['score' => 87.60, 'status' => 'Waiting'],
        ]],
        // 1 unreserved vacancy (5/6) -> #1 & #2 Waiting ("Offer Vacant Slot" button ready!)
        ['scholarship_id' => 9,  'target_slots' => 6, 'entries' => [
            ['score' => 92.10, 'status' => 'Waiting'],
            ['score' => 89.50, 'status' => 'Waiting'],
        ]],
        // Full (5/5) External DOST -> 2 Waiting (#1, #2)
        ['scholarship_id' => 11, 'target_slots' => 5, 'entries' => [
            ['score' => 95.20, 'status' => 'Waiting'],
            ['score' => 91.80, 'status' => 'Waiting'],
        ]],
    ];

    $pickShortlisted = $pdo->prepare("
        SELECT a.ApplicationID, a.UserID, s.CreatedBy
        FROM application a
        JOIN scholarship s ON s.ScholarshipID = a.ScholarshipID
        LEFT JOIN application_waitlist w ON w.ApplicationID = a.ApplicationID
        WHERE a.ScholarshipID = ? AND a.Status IN ('Shortlisted', 'Scored') AND w.WaitlistID IS NULL
        ORDER BY a.GPA ASC, a.DateSubmitted ASC
        LIMIT ?
    ");
    $insertWaitlist = $pdo->prepare("
        INSERT INTO application_waitlist
            (ApplicationID, ScholarshipID, RankPosition, RankingScore, Status, PlacedBy, PlacedAt, OfferedBy, OfferedAt)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");

    $waitlistAdded = 0;
    foreach ($waitlistPlans as $plan) {
        $sid = $plan['scholarship_id'];
        $saveSlot->execute([$sid]);
        $pdo->prepare('UPDATE scholarship SET NumberOfSlots = ? WHERE ScholarshipID = ?')
            ->execute([$plan['target_slots'], $sid]);

        $needed = count($plan['entries']);
        $pickShortlisted->bindValue(1, $sid, PDO::PARAM_INT);
        $pickShortlisted->bindValue(2, $needed, PDO::PARAM_INT);
        $pickShortlisted->execute();
        $candidates = $pickShortlisted->fetchAll(PDO::FETCH_ASSOC);

        foreach ($candidates as $idx => $cand) {
            $cfg = $plan['entries'][$idx];
            $appId = (int) $cand['ApplicationID'];
            $adminId = (int) ($cand['CreatedBy'] ?: $internalAdmin);
            $rank = $idx + 1;
            $status = $cfg['status'];
            $placedAt = date('Y-m-d H:i:s', strtotime('-' . (4 - min(3, $idx)) . ' days'));
            $offeredBy = ($status === 'Offered') ? $adminId : null;
            $offeredAt = ($status === 'Offered') ? date('Y-m-d H:i:s', strtotime('-6 hours')) : null;

            $appStatus = ($status === 'Offered') ? 'Waitlist Offered' : 'Waitlisted';
            $pdo->prepare('UPDATE application SET Status = ?, TotalScore = ?, LastSavedAt = NOW() WHERE ApplicationID = ?')
                ->execute([$appStatus, $cfg['score'], $appId]);

            $insertWaitlist->execute([
                $appId,
                $sid,
                $rank,
                $cfg['score'],
                $status,
                $adminId,
                $placedAt,
                $offeredBy,
                $offeredAt,
            ]);
            $waitlistId = (int) $pdo->lastInsertId();
            $trackDemo->execute(['application_waitlist', $waitlistId]);
            $waitlistAdded++;
        }

        refreshWaitlistRanks($pdo, $sid);
    }

    $pdo->commit();
    echo "Seeded $appealsAdded appeals and $waitlistAdded waitlist entries successfully.\n";
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    fwrite(STDERR, 'ERROR: ' . $e->getMessage() . "\n");
    exit(1);
}
