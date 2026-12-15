<?php
// ✨ APPROVAL RULES: checked before any application is approved
//   1. Slots: a scholarship cannot have more approved scholars than its NumberOfSlots (no limit when empty).
//   2. Single grant: a student cannot hold two scholarships when either one does not allow dual grants
//      (scholarship.AllowsDual = 'No').
// approvalBlocker() returns the reason it cannot be approved, or null when it can.
// Renewals (scholar_renewals → 'Renewed') re-confirm an existing scholar and are not checked again.

if (!function_exists('approvalBlocker')) {

function approvalBlockerDetails(PDO $pdo, int $application_id): ?array {
    $stmt = $pdo->prepare("
        SELECT a.ApplicationID, a.UserID, a.Status, s.ScholarshipID, s.Name, s.NumberOfSlots, s.AllowsDual,
               CONCAT(u.FirstName, ' ', u.LastName) AS Student
        FROM application a
        JOIN scholarship s ON s.ScholarshipID = a.ScholarshipID
        JOIN users u ON u.UserID = a.UserID
        WHERE a.ApplicationID = ?");
    $stmt->execute([$application_id]);
    $app = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$app || $app['Status'] === 'Approved') return null;   // nothing to check / already counted

    // A student who cannot legally hold this grant is not a qualified waitlist candidate.
    $held = $pdo->prepare("
        SELECT s.Name, s.AllowsDual
        FROM application a JOIN scholarship s ON s.ScholarshipID = a.ScholarshipID
        WHERE a.UserID = ? AND a.Status = 'Approved' AND a.ApplicationID <> ?");
    $held->execute([$app['UserID'], $application_id]);
    foreach ($held->fetchAll(PDO::FETCH_ASSOC) as $h) {
        if ($app['AllowsDual'] !== 'Yes' || $h['AllowsDual'] !== 'Yes') {
            $which = $app['AllowsDual'] !== 'Yes' ? $app['Name'] : $h['Name'];
            return ['code' => 'dual_grant', 'message' => "{$app['Student']} is already a scholar of {$h['Name']}, and {$which} does not allow holding another scholarship at the same time."];
        }
    }

    // 1. Slots
    if ($app['NumberOfSlots'] !== null && (int) $app['NumberOfSlots'] > 0) {
        $count = $pdo->prepare("SELECT COUNT(*) FROM application WHERE ScholarshipID = ? AND Status = 'Approved'");
        $count->execute([$app['ScholarshipID']]);
        $approved = (int) $count->fetchColumn();
        if ($approved >= (int) $app['NumberOfSlots']) {
            return ['code' => 'slots_full', 'message' => "{$app['Name']} is already full ({$approved} of {$app['NumberOfSlots']} slots taken). {$app['Student']} will be placed on the ranked waitlist."];
        }
    }
    return null;
}

function approvalBlocker(PDO $pdo, int $application_id): ?string {
    $details = approvalBlockerDetails($pdo, $application_id);
    return $details['message'] ?? null;
}

// How full a scholarship is, for showing next to the approve buttons: ['approved' => n, 'slots' => n|null]
function scholarshipSlotUse(PDO $pdo, int $scholarship_id): array {
    $stmt = $pdo->prepare("SELECT NumberOfSlots, (SELECT COUNT(*) FROM application WHERE ScholarshipID = s.ScholarshipID AND Status = 'Approved') AS approved FROM scholarship s WHERE ScholarshipID = ?");
    $stmt->execute([$scholarship_id]);
    $r = $stmt->fetch(PDO::FETCH_ASSOC) ?: ['NumberOfSlots' => null, 'approved' => 0];
    return ['approved' => (int) $r['approved'], 'slots' => $r['NumberOfSlots'] !== null ? (int) $r['NumberOfSlots'] : null];
}

// Auto-withdraw a student's other open (non-approved) applications when they are approved for a non-dual scholarship
// Records the exact reason, notifies the student in-app, and optionally emails them.
function withdrawConflictingApplicationsOnApproval(PDO $pdo, int $application_id, int $actor_id = 0, bool $notify_student = true): int {
    $st = $pdo->prepare("
        SELECT a.UserID, s.Name, s.AllowsDual, u.Email, u.FirstName
        FROM application a
        JOIN scholarship s ON s.ScholarshipID = a.ScholarshipID
        JOIN users u ON u.UserID = a.UserID
        WHERE a.ApplicationID = ?
    ");
    $st->execute([$application_id]);
    $app = $st->fetch(PDO::FETCH_ASSOC);
    if (!$app) return 0;

    $others = $pdo->prepare("
        SELECT a.ApplicationID, s.Name AS ScholarshipName, s.AllowsDual
        FROM application a
        JOIN scholarship s ON s.ScholarshipID = a.ScholarshipID
        WHERE a.UserID = ?
          AND a.ApplicationID <> ?
          AND a.Status IN ('Draft', 'Pending', 'Submitted', 'Under Review', 'Under_Review', 'For Resubmission', 'Shortlisted', 'Scored', 'Waitlisted', 'Waitlist Offered')
    ");
    $others->execute([(int) $app['UserID'], $application_id]);
    $toWithdraw = [];
    foreach ($others->fetchAll(PDO::FETCH_ASSOC) as $o) {
        if ($app['AllowsDual'] !== 'Yes' || $o['AllowsDual'] !== 'Yes') {
            $toWithdraw[] = $o;
        }
    }
    if (!$toWithdraw) return 0;

    $ids = array_map(fn($o) => (int) $o['ApplicationID'], $toWithdraw);
    $in = implode(',', $ids);
    $reason = "Automatically closed under the dual scholarship restriction: you have already been approved for {$app['Name']}.";

    $upd = $pdo->prepare("UPDATE application SET Status = 'Withdrawn', ResubmissionAllowed = 0, RejectionReason = ?, LastSavedAt = NOW() WHERE ApplicationID IN ($in)");
    $upd->execute([$reason]);
    try {
        $pdo->exec("UPDATE application_waitlist SET Status = 'Removed' WHERE ApplicationID IN ($in) AND Status IN ('Active', 'Waitlisted', 'Offered')");
    } catch (Throwable $e) {}

    if ($notify_student) {
        require_once __DIR__ . '/email_config.php';
    }
    $nStmt = $pdo->prepare("INSERT INTO notifications (UserID, Title, Message, Type) VALUES (?, ?, ?, 'warning')");
    foreach ($toWithdraw as $o) {
        $wid = (int) $o['ApplicationID'];
        if (function_exists('snapshotApplicationVersion')) {
            try {
                snapshotApplicationVersion($pdo, $wid, 'Auto-Withdrawn', $actor_id, $reason);
            } catch (Throwable $e) {}
        }
        if ($notify_student) {
            try {
                $nStmt->execute([
                    (int) $app['UserID'],
                    'Application Closed (Dual Scholarship Policy)',
                    "Your application for {$o['ScholarshipName']} was automatically closed. Reason: $reason"
                ]);
            } catch (Throwable $e) {}
            try {
                if (!empty($app['Email']) && function_exists('sendScholarshipEmail')) {
                    sendScholarshipEmail($app['Email'], $app['FirstName'], $o['ScholarshipName'], 'Withdrawn', $reason);
                }
            } catch (Throwable $e) {
                error_log('Auto-withdraw email failed: ' . $e->getMessage());
            }
        }
    }
    return count($toWithdraw);
}

}
