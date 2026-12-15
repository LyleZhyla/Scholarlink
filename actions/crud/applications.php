<?php
if (!defined('PROCESS_CRUD_ROUTER')) { http_response_code(403); exit('Forbidden'); }

// ==========================================
// MODULE: EXTERNAL ADMIN SCORING
// ==========================================
if ($module === 'applications' && $action === 'score') {
    $application_id = (int) $_POST['id'];
    if(($_POST['coi_certification']??'')!=='1'){
        $_SESSION['error']='You must certify that no prohibited relationship or conflict of interest exists before scoring.';
        header("Location: " . ($_SESSION['role'] === 'External_Admin' ? '../external_admin/score.php' : '../super_admin/manage_applications.php'));exit;
    }

    // The server calculates the weighted total from the frozen application rubric.
    $current = $pdo->prepare("SELECT Status FROM application WHERE ApplicationID = ?");
    $current->execute([$application_id]);
    $current_status = $current->fetchColumn();
    $score_error = !in_array($current_status, ['Pending', 'Submitted', 'Under Review', 'Shortlisted'], true) ? "This application is already $current_status, so it can no longer be scored." : null;
    if ($score_error) {
        $_SESSION['error'] = $score_error;
        header("Location: " . ($_SESSION['role'] === 'External_Admin' ? '../external_admin/score.php' : '../super_admin/manage_applications.php'));
        exit();
    }
    $workflow_managed = applicationUsesConfiguredWorkflow($pdo, $application_id);

    try {
        $pdo->beginTransaction();
        recordNoConflictDeclaration($pdo,$application_id,(int)$_SESSION['user_id']);
        $rubric = applicationRubric($pdo, $application_id);
        $calculation = calculateRubricScore($rubric, (array)($_POST['criteria_scores'] ?? []), (array)($_POST['criteria_comments'] ?? []), (string)($_POST['evaluator_comments'] ?? ''));
        $total_score = $calculation['weighted_score'];
        saveApplicationScorecard($pdo, $application_id, (int)$_SESSION['user_id'], $rubric, $calculation, (string)($_POST['evaluator_comments'] ?? ''));
        $next_status = $calculation['result'] === 'Passed' ? 'Shortlisted' : 'Under Review';
        $stmt = $pdo->prepare("
            UPDATE application 
            SET TotalScore = :score
                " . ($workflow_managed ? '' : ", Status = :next_status") . "
            WHERE ApplicationID = :id
        ");
        $update = ['score' => $total_score, 'id' => $application_id];
        if (!$workflow_managed) $update['next_status'] = $next_status;
        $stmt->execute($update);
        $pdo->prepare("UPDATE evaluation_assignments SET AssignmentStatus='Completed',EndedAt=NOW() WHERE ApplicationID=? AND EvaluatorID=? AND AssignmentStatus='Active'")->execute([$application_id,$_SESSION['user_id']]);
        
        // ✨ NEW: NOTIFY THE STUDENT!
        $info_stmt = $pdo->prepare("SELECT a.UserID, sch.Name FROM application a JOIN scholarship sch ON a.ScholarshipID = sch.ScholarshipID WHERE a.ApplicationID = ?");
        $info_stmt->execute([$application_id]);
        $info = $info_stmt->fetch();
        if ($info) {
            $notif_stmt = $pdo->prepare("INSERT INTO notifications (UserID, Title, Message, Type) VALUES (?, ?, ?, ?)");
            $notif_stmt->execute([
                $info['UserID'],
                "Application Evaluated! ✍️",
                $workflow_managed
                    ? "Your application for the " . $info['Name'] . " has been officially scored. It will advance according to the sponsor's configured review stages."
                    : "Your application for the " . $info['Name'] . " has been officially scored and Shortlisted by an evaluator.",
                "info"
            ]);
        }

        $_SESSION['success'] = $workflow_managed
            ? "Score saved ($total_score/100). Complete the assigned workflow stage to advance the application."
            : "Application scored $total_score/100 ({$calculation['result']}).";
        logAudit($pdo,(int)$_SESSION['user_id'],'Conflict-Free Evaluation Completed',"Application #$application_id rubric score $total_score/100; result {$calculation['result']}; passing score {$calculation['passing_score']}.");
        $pdo->commit();
    } catch (Throwable $e) {
        if($pdo->inTransaction())$pdo->rollBack();
        $_SESSION['error'] = "Evaluation Error: " . $e->getMessage();
    }
    header("Location: " . ($_SESSION['role'] === 'External_Admin' ? '../external_admin/score.php' : '../super_admin/manage_applications.php'));
    exit();
}

// ==========================================
// MODULE: STATUS UPDATES (INTERNAL ADMIN)
// ==========================================
if ($module === 'applications' && $action === 'update_status') {
    $app_id = $_POST['id'] ?? null;
    $status = $_POST['status'] ?? '';
    $allowed_statuses = ['Submitted', 'Under Review', 'For Resubmission', 'Shortlisted', 'Approved', 'Rejected', 'Disqualified'];
    if (!in_array($status, $allowed_statuses, true)) {
        $_SESSION['error'] = 'Invalid application status.';
        header("Location: " . safeRedirectUrl($_SERVER['HTTP_REFERER'] ?? '', '../admin_login.php'));
        exit();
    }
    if ($status === 'Approved' && applicationUsesConfiguredWorkflow($pdo, (int) $app_id)) {
        $_SESSION['error'] = 'This scholarship uses a configured approval workflow. Complete its Final Approval task instead of bypassing the sponsor stages.';
        header('Location: ' . manageApplicationsUrl('review=workflow_tasks.php')); exit;
    }
    
    // Slots and single-grant rules (includes/approval_rules.php)
    if ($app_id && $status === 'Approved') {
        require_once dirname(__DIR__, 2) . '/includes/waitlist.php';
        try {
            $waitlisted = waitlistIfScholarshipFull($pdo, (int) $app_id, (int) $_SESSION['user_id']);
            if ($waitlisted) {
                $_SESSION['success'] = "All slots are filled. The qualified applicant was placed at rank #{$waitlisted['rank']} on the waitlist.";
                header('Location: ' . manageApplicationsUrl('tab=waitlist'));
                exit();
            }
        } catch (Throwable $e) {
            $_SESSION['error'] = 'Not approved: ' . $e->getMessage();
            header("Location: " . safeRedirectUrl($_SERVER['HTTP_REFERER'] ?? '', $_SESSION['role'] === 'Super_Admin' ? '../super_admin/scholarships.php' : '../external_admin/scholarships.php'));
            exit();
        }
    }

    if ($app_id && !empty($status)) {
        $rejection_reason = trim(mb_substr((string) ($_POST['rejection_reason'] ?? ''), 0, 1000));
        if (in_array($status, ['Rejected', 'Disqualified'], true) && $rejection_reason === '') {
            // Auto-detect dual scholarship restriction reason if the applicant already holds an approved non-dual grant
            require_once dirname(__DIR__, 2) . '/includes/approval_rules.php';
            $blocker = approvalBlockerDetails($pdo, (int) $app_id);
            if ($blocker && ($blocker['code'] ?? '') === 'dual_grant') {
                $rejection_reason = $blocker['message'];
            }
        }
        try {
            $appeal_deadline = null;
            if (in_array($status, ['Rejected', 'Disqualified'], true)) {
                $appeal_deadline = setApplicationDecision($pdo, (int) $app_id, $status);
                $pdo->prepare("UPDATE application SET ResubmissionAllowed = 0, RejectionReason = ?, LastSavedAt = NOW() WHERE ApplicationID = ?")
                    ->execute([$rejection_reason !== '' ? $rejection_reason : null, $app_id]);
            } else {
                $stmt = $pdo->prepare("UPDATE application SET Status = :status, ResubmissionAllowed = :allowed, RejectionReason = NULL, LastSavedAt = NOW() WHERE ApplicationID = :id");
                $stmt->execute(['status' => $status, 'allowed' => $status === 'For Resubmission' ? 1 : 0, 'id' => $app_id]);
            }
            $ver_note = $rejection_reason !== '' ? "Status changed to $status — Reason: $rejection_reason" : "Status changed to $status";
            snapshotApplicationVersion($pdo, (int) $app_id, $status === 'For Resubmission' ? 'Correction Requested' : 'Status Changed', (int) $_SESSION['user_id'], $ver_note);

            $info_stmt = $pdo->prepare("
                SELECT u.Email, u.FirstName, sch.Name AS scholarship_name, sch.ScholarshipID, sch.NumberOfSlots, sch.CreatedBy, a.UserID 
                FROM application a
                JOIN users u ON a.UserID = u.UserID
                JOIN scholarship sch ON a.ScholarshipID = sch.ScholarshipID
                WHERE a.ApplicationID = :aid
            ");
            $info_stmt->execute(['aid' => $app_id]);
            $info = $info_stmt->fetch();

            $emailed = null;   // true sent, false failed, null no email address
            if ($info && $status === 'Approved') {
                // Enforce dual-scholarship restriction: close any other open non-dual applications for this scholar
                require_once dirname(__DIR__, 2) . '/includes/approval_rules.php';
                withdrawConflictingApplicationsOnApproval($pdo, (int) $app_id, (int) ($_SESSION['user_id'] ?? 0));
                // ✨ Approved: the student gets their Approval Notice (email with PDF + portal notification)
                require_once dirname(__DIR__, 2) . '/includes/award_notice.php';
                $emailed = notifyAwardee($pdo, (int) $app_id);
            } elseif ($info) {
                // ✨ LIGTAS NA EMAIL SENDER: Hindi magka-crash ang system kahit walang internet o SMTP!
                try {
                    if (!empty($info['Email']) && function_exists('sendScholarshipEmail')) {
                        $emailed = (bool) sendScholarshipEmail($info['Email'], $info['FirstName'], $info['scholarship_name'], $status, $rejection_reason);
                    }
                } catch (Exception $mail_e) {
                    $emailed = false;
                    error_log("Email sending failed: " . $mail_e->getMessage());
                }

                // In-App Notification
                try {
                    $notif_title = "Status Update: " . $status;
                    $reason_suffix = $rejection_reason !== '' ? " Reason: $rejection_reason" : '';
                    $notif_msg = $status === 'For Resubmission'
                        ? "Corrections are required for your " . $info['scholarship_name'] . " application.$reason_suffix Open My Applications, edit the requested documents, then resubmit."
                        : (in_array($status, ['Rejected', 'Disqualified'], true)
                            ? "Your application for the {$info['scholarship_name']} was $status.$reason_suffix You may file a formal appeal from My Applications until $appeal_deadline."
                            : "Your application for the " . $info['scholarship_name'] . " has been updated to: " . $status . ".");
                    $notif_type = in_array($status, ['Rejected', 'Disqualified'], true) ? 'danger' : (($status === 'Approved') ? 'success' : 'info');
                    
                    $notif_stmt = $pdo->prepare("INSERT INTO notifications (UserID, Title, Message, Type) VALUES (:uid, :title, :msg, :type)");
                    $notif_stmt->execute(['uid' => $info['UserID'], 'title' => $notif_title, 'msg' => $notif_msg, 'type' => $notif_type]);
                } catch (Exception $e) {
                    error_log("Notification Error: " . $e->getMessage());
                }
            }

            if ($info) {
                // AUTO-DEACTIVATION CHECK
                if ($status === 'Approved' && $info['NumberOfSlots'] > 0) {
                    $count_stmt = $pdo->prepare("SELECT COUNT(*) FROM application WHERE ScholarshipID = ? AND Status = 'Approved'");
                    $count_stmt->execute([$info['ScholarshipID']]);
                    $approved_count = $count_stmt->fetchColumn();

                    if ($approved_count >= $info['NumberOfSlots']) {
                        $pdo->prepare("UPDATE scholarship SET Status = 'Inactive' WHERE ScholarshipID = ?")->execute([$info['ScholarshipID']]);

                        $ext_msg = "Your scholarship program '{$info['scholarship_name']}' is now FULL ({$approved_count}/{$info['NumberOfSlots']} slots) and has been automatically deactivated.";
                        $notif = $pdo->prepare("INSERT INTO notifications (UserID, Title, Message, Type) VALUES (?, 'Scholarship Full', ?, 'warning')");
                        $notif->execute([$info['CreatedBy'], $ext_msg]);

                        $int_msg = "The scholarship program '{$info['scholarship_name']}' has reached its maximum quota ({$approved_count}/{$info['NumberOfSlots']} slots) and was auto-deactivated.";
                        $internal_admins = $pdo->query("SELECT UserID FROM users WHERE Role = 'Internal_Admin'")->fetchAll(PDO::FETCH_COLUMN);
                        foreach($internal_admins as $admin_id) { 
                            $notif->execute([$admin_id, $int_msg]); 
                        }
                    }
                }
            }
            // say what really reached the student (an email that could not be sent is not claimed)
            $_SESSION['success'] = "Status updated to $status. " . ($emailed === true ? 'The student was notified by email and in the portal.'
                : ($emailed === false ? 'The student was notified in the portal, but the email could not be sent (check the email settings).' : 'The student was notified in the portal.'));
        } catch (Exception $e) {
            $_SESSION['error'] = "Error: " . $e->getMessage();
        }
    }
    
    $redirect = safeRedirectUrl($_SERVER['HTTP_REFERER'] ?? '', $_SESSION['role'] === 'Super_Admin' ? '../super_admin/scholarships.php' : '../external_admin/scholarships.php');
    header("Location: " . $redirect);
    exit();
}


// ==========================================
// ==========================================
// MODULE: BULK APPLICATION STATUS UPDATES
// ==========================================
if ($module === 'applications' && $action === 'bulk_update_status') {
    $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['application_ids'] ?? [])), fn($id) => $id > 0)));
    $status = (string) ($_POST['status'] ?? '');
    $allowed_bulk = ['Shortlisted', 'Approved', 'Rejected', 'For Resubmission'];
    $return_tab = in_array($_POST['return_tab'] ?? '', ['pending', 'shortlisted', 'approved', 'rejected', 'waitlist'], true) ? $_POST['return_tab'] : 'pending';
    $redirect_url = manageApplicationsUrl('tab=' . urlencode($return_tab));

    if (!$ids || !in_array($status, $allowed_bulk, true)) {
        $_SESSION['error'] = 'Select at least one application and a valid bulk action.';
        header('Location: ' . $redirect_url);
        exit();
    }

    require_once dirname(__DIR__, 2) . '/includes/application_authority.php';
    require_once dirname(__DIR__, 2) . '/includes/waitlist.php';
    require_once dirname(__DIR__, 2) . '/includes/award_notice.php';

    $role = (string) ($_SESSION['role'] ?? '');
    $me = (int) ($_SESSION['user_id'] ?? 0);
    $updated = 0;
    $waitlisted_cnt = 0;
    $skipped = 0;
    $skip_reasons = [];

    foreach ($ids as $aid) {
        try {
            $authority = getApplicationAuthority($pdo, $aid);
            if (!$authority || !canDecideApplication($authority, $role, $me)) {
                $skipped++;
                $skip_reasons['no authority'] = ($skip_reasons['no authority'] ?? 0) + 1;
                continue;
            }
            if ($status === 'Approved' && applicationUsesConfiguredWorkflow($pdo, $aid)) {
                $skipped++;
                $skip_reasons['configured workflow'] = ($skip_reasons['configured workflow'] ?? 0) + 1;
                continue;
            }
            if ($status === 'Approved') {
                $wl = waitlistIfScholarshipFull($pdo, $aid, $me);
                if ($wl) {
                    $waitlisted_cnt++;
                    continue;
                }
            }

            $bulk_reason = trim(mb_substr((string) ($_POST['rejection_reason'] ?? ''), 0, 1000));
            $item_reason = $bulk_reason;
            if ($status === 'Rejected' && $item_reason === '') {
                require_once dirname(__DIR__, 2) . '/includes/approval_rules.php';
                $blk = approvalBlockerDetails($pdo, $aid);
                if ($blk && ($blk['code'] ?? '') === 'dual_grant') {
                    $item_reason = $blk['message'];
                }
            }

            $appeal_deadline = null;
            if ($status === 'Rejected') {
                $appeal_deadline = setApplicationDecision($pdo, $aid, $status);
                $pdo->prepare("UPDATE application SET ResubmissionAllowed = 0, RejectionReason = ?, LastSavedAt = NOW() WHERE ApplicationID = ?")
                    ->execute([$item_reason !== '' ? $item_reason : null, $aid]);
            } else {
                $pdo->prepare("UPDATE application SET Status = ?, ResubmissionAllowed = ?, RejectionReason = NULL, LastSavedAt = NOW() WHERE ApplicationID = ?")
                    ->execute([$status, $status === 'For Resubmission' ? 1 : 0, $aid]);
            }
            $ver_note = $item_reason !== '' ? "Bulk updated to $status — Reason: $item_reason" : "Bulk updated to $status";
            snapshotApplicationVersion($pdo, $aid, $status === 'For Resubmission' ? 'Correction Requested' : 'Bulk Status Changed', $me, $ver_note);

            $info_stmt = $pdo->prepare("SELECT u.Email, u.FirstName, sch.Name AS scholarship_name, sch.ScholarshipID, sch.NumberOfSlots, a.UserID FROM application a JOIN users u ON a.UserID = u.UserID JOIN scholarship sch ON a.ScholarshipID = sch.ScholarshipID WHERE a.ApplicationID = ?");
            $info_stmt->execute([$aid]);
            $info = $info_stmt->fetch(PDO::FETCH_ASSOC);

            if ($info && $status === 'Approved') {
                require_once dirname(__DIR__, 2) . '/includes/approval_rules.php';
                withdrawConflictingApplicationsOnApproval($pdo, $aid, $me);
                notifyAwardee($pdo, $aid);
                if (!empty($info['NumberOfSlots']) && (int) $info['NumberOfSlots'] > 0) {
                    $cntSt = $pdo->prepare("SELECT COUNT(*) FROM application WHERE ScholarshipID = ? AND Status = 'Approved'");
                    $cntSt->execute([$info['ScholarshipID']]);
                    if ((int) $cntSt->fetchColumn() >= (int) $info['NumberOfSlots']) {
                        $pdo->prepare("UPDATE scholarship SET Status = 'Inactive' WHERE ScholarshipID = ?")->execute([$info['ScholarshipID']]);
                    }
                }
            } elseif ($info) {
                $reason_suffix = $item_reason !== '' ? " Reason: $item_reason" : '';
                $notif_title = "Status Update: $status";
                $notif_msg = $status === 'For Resubmission'
                    ? "Corrections are required for your {$info['scholarship_name']} application.$reason_suffix Open My Applications to update and resubmit."
                    : ($status === 'Rejected'
                        ? "Your application for the {$info['scholarship_name']} was Rejected.$reason_suffix You may file an appeal until $appeal_deadline."
                        : "Your application for the {$info['scholarship_name']} has been updated to: $status.");
                $notif_type = $status === 'Rejected' ? 'danger' : ($status === 'For Resubmission' ? 'warning' : 'info');
                $pdo->prepare("INSERT INTO notifications (UserID, Title, Message, Type) VALUES (?, ?, ?, ?)")
                    ->execute([$info['UserID'], $notif_title, $notif_msg, $notif_type]);
                try {
                    if (!empty($info['Email']) && function_exists('sendScholarshipEmail')) {
                        sendScholarshipEmail($info['Email'], $info['FirstName'], $info['scholarship_name'], $status, $item_reason);
                    }
                } catch (Throwable $me_err) {
                    error_log('Bulk status email failed: ' . $me_err->getMessage());
                }
            }
            $updated++;
        } catch (Throwable $e) {
            $skipped++;
            $skip_reasons[$e->getMessage()] = ($skip_reasons[$e->getMessage()] ?? 0) + 1;
        }
    }

    logAudit($pdo, $me, 'Bulk Application Update', "Bulk updated $updated application(s) to $status" . ($waitlisted_cnt ? ", $waitlisted_cnt waitlisted" : '') . ($skipped ? ", $skipped skipped" : '') . '.');
    $parts = [];
    if ($updated > 0) $parts[] = "$updated updated to $status";
    if ($waitlisted_cnt > 0) $parts[] = "$waitlisted_cnt placed on waitlist (slots full)";
    if ($skipped > 0) {
        $reasons = implode(', ', array_map(fn($r, $n) => "$n $r", array_keys($skip_reasons), $skip_reasons));
        $parts[] = "$skipped skipped ($reasons)";
    }
    $_SESSION[$updated > 0 || $waitlisted_cnt > 0 ? 'success' : 'error'] = 'Bulk action finished: ' . implode(' · ', $parts) . '.';
    header('Location: ' . $redirect_url);
    exit();
}

// ==========================================
// MODULE: DOCUMENT VERIFICATION (EXTERNAL ADMIN & SUPER ADMIN)
// ==========================================
if ($module === 'verification') {
    $document_id = $_POST['id'] ?? null;
    $status = $_POST['status'] ?? '';

    // Providers and Internal Admins may only verify documents for applications under their authority
    if ($document_id && in_array($_SESSION['role'] ?? '', ['External_Admin', 'Internal_Admin'], true)) {
        require_once dirname(__DIR__, 2) . '/includes/application_authority.php';
        $owner = $pdo->prepare("SELECT ApplicationID FROM submitted_document WHERE SubmittedDocID = ?");
        $owner->execute([$document_id]);
        $authority = getApplicationAuthority($pdo, (int) $owner->fetchColumn());
        if (!$authority || !canDecideApplication($authority, $_SESSION['role'], $_SESSION['user_id'])) {
            $_SESSION['error'] = "You do not have authority to verify documents for this scholarship.";
            $fallback = ($_SESSION['role'] === 'External_Admin') ? '../external_admin/verify.php' : '../internal_admin/manage_applications.php';
            header("Location: $fallback");
            exit();
        }
    }

    if ($document_id && in_array($status, ['Verified', 'Rejected'])) {
        try {
            $pdo->prepare("UPDATE submitted_document SET VerificationStatus = :status WHERE SubmittedDocID = :did")->execute(['status' => $status, 'did' => $document_id]);
            $pdo->prepare("INSERT INTO audit_log (UserID, ActionPerformed, ActionDate, Description, IPAddress) VALUES (?, ?, NOW(), ?, ?)")->execute([$_SESSION['user_id'], "Document $status", "Evaluator marked Document #$document_id as $status", $_SERVER['REMOTE_ADDR']]);

            $info_stmt = $pdo->prepare("SELECT a.ApplicationID, a.UserID, dr.DocumentName, sch.Name AS ScholarshipName FROM submitted_document sd JOIN application a ON sd.ApplicationID = a.ApplicationID JOIN document_requirement dr ON sd.RequirementID = dr.RequirementID JOIN scholarship sch ON a.ScholarshipID = sch.ScholarshipID WHERE sd.SubmittedDocID = ?");
            $info_stmt->execute([$document_id]);
            $info = $info_stmt->fetch();
            
            if ($info) {
                if ($status === 'Rejected') {
                    $pdo->prepare("UPDATE application SET Status = 'For Resubmission', ResubmissionAllowed = 1, LastSavedAt = NOW() WHERE ApplicationID = ? AND Status NOT IN ('Approved', 'Rejected', 'Withdrawn')")
                        ->execute([$info['ApplicationID']]);
                    snapshotApplicationVersion($pdo, (int) $info['ApplicationID'], 'Correction Requested', (int) $_SESSION['user_id'], "Rejected document: {$info['DocumentName']}");
                }
                $type = ($status === 'Verified') ? 'success' : 'danger';
                $title = ($status === 'Verified') ? 'Document Verified ✅' : 'Document Rejected 🛑';
                $msg = $status === 'Rejected'
                    ? "Your document '" . $info['DocumentName'] . "' for the " . $info['ScholarshipName'] . " needs correction. Replace it in My Applications and resubmit."
                    : "Your document '" . $info['DocumentName'] . "' for the " . $info['ScholarshipName'] . " has been officially verified.";
                $pdo->prepare("INSERT INTO notifications (UserID, Title, Message, Type) VALUES (?, ?, ?, ?)")->execute([$info['UserID'], $title, $msg, $type]);
            }
            $_SESSION['success'] = "Document #$document_id successfully marked as $status.";
        } catch (PDOException $e) { $_SESSION['error'] = "Verification Error: " . $e->getMessage(); }
    }
    $redirect = safeRedirectUrl($_SERVER['HTTP_REFERER'] ?? '', '../external_admin/verify.php');
    header("Location: " . $redirect);
    exit();
}

// ==========================================
// MODULE: INTERNAL ADMIN FINAL DECISIONS
// ==========================================
if ($module === 'applications' && $action === 'final_decision') {
    $application_id = $_POST['application_id'];
    $status = $_POST['status'];
    if ($status === 'Approved' && applicationUsesConfiguredWorkflow($pdo, (int) $application_id)) {
        $_SESSION['error'] = 'Direct approval is disabled for this scholarship. Complete the configured Final Approval workflow task.';
        header('Location: ' . manageApplicationsUrl('review=workflow_tasks.php')); exit;
    }

    // Slots and single-grant rules (includes/approval_rules.php)
    if ($status === 'Approved') {
        require_once dirname(__DIR__, 2) . '/includes/waitlist.php';
        try {
            $waitlisted = waitlistIfScholarshipFull($pdo, (int) $application_id, (int) $_SESSION['user_id']);
            if ($waitlisted) {
                $_SESSION['success'] = "All slots are filled. The qualified applicant was placed at rank #{$waitlisted['rank']} on the waitlist.";
                header('Location: ' . manageApplicationsUrl('tab=waitlist'));
                exit();
            }
        } catch (Throwable $e) {
            $_SESSION['error'] = 'Not approved: ' . $e->getMessage();
            $decision_pages = ['Internal_Admin' => '../internal_admin/shortlist.php', 'External_Admin' => '../external_admin/manage_applications.php', 'Super_Admin' => '../super_admin/manage_applications.php'];
            header("Location: " . safeRedirectUrl($_SERVER['HTTP_REFERER'] ?? '', $decision_pages[$_SESSION['role']]));
            exit();
        }
    }

    if (in_array($status, ['Approved', 'Rejected', 'Disqualified'], true)) {
        try {
            $appeal_deadline = setApplicationDecision($pdo, (int) $application_id, $status);
            snapshotApplicationVersion($pdo, (int) $application_id, 'Final Decision', (int) $_SESSION['user_id'], "Application marked as $status");

            $log = $pdo->prepare("INSERT INTO audit_log (UserID, ActionPerformed, ActionDate, Description, IPAddress) VALUES (?, ?, NOW(), ?, ?)");
            $log->execute([$_SESSION['user_id'], "Application $status", str_replace('_', ' ', $_SESSION['role']) . " marked Application #$application_id as $status", $_SERVER['REMOTE_ADDR']]);

            $info_stmt = $pdo->prepare("
                SELECT a.UserID, u.Email, u.FirstName, sch.Name, sch.ScholarshipID, sch.NumberOfSlots, sch.CreatedBy 
                FROM application a 
                JOIN scholarship sch ON a.ScholarshipID = sch.ScholarshipID 
                JOIN users u ON a.UserID = u.UserID
                WHERE a.ApplicationID = ?
            ");
            $info_stmt->execute([$application_id]);
            $info = $info_stmt->fetch();
            
            if ($info) {
                if ($status === 'Approved') {
                    // ✨ The student gets their Approval Notice (email with PDF + portal notification)
                    require_once dirname(__DIR__, 2) . '/includes/award_notice.php';
                    $emailed = notifyAwardee($pdo, (int) $application_id);
                } else {
                    $notif_stmt = $pdo->prepare("INSERT INTO notifications (UserID, Title, Message, Type) VALUES (?, ?, ?, 'danger')");
                    $notif_stmt->execute([$info['UserID'], 'Application Update', "Your application for {$info['Name']} has been reviewed and marked as $status. You may file a formal appeal from My Applications until $appeal_deadline."]);

                    if (!empty($info['Email'])) {
                        $emailed = (bool) sendScholarshipEmail($info['Email'], $info['FirstName'], $info['Name'], $status);
                    }
                }

                // ✨ AUTO-DEACTIVATION CHECK
                if ($status === 'Approved' && $info['NumberOfSlots'] > 0) {
                    $count_stmt = $pdo->prepare("SELECT COUNT(*) FROM application WHERE ScholarshipID = ? AND Status = 'Approved'");
                    $count_stmt->execute([$info['ScholarshipID']]);
                    $approved_count = $count_stmt->fetchColumn();

                    if ($approved_count >= $info['NumberOfSlots']) {
                        $pdo->prepare("UPDATE scholarship SET Status = 'Inactive' WHERE ScholarshipID = ?")->execute([$info['ScholarshipID']]);

                        $ext_msg = "Your scholarship program '{$info['Name']}' is now FULL ({$approved_count}/{$info['NumberOfSlots']} slots) and has been automatically deactivated.";
                        $notif = $pdo->prepare("INSERT INTO notifications (UserID, Title, Message, Type) VALUES (?, 'Scholarship Full', ?, 'warning')");
                        $notif->execute([$info['CreatedBy'], $ext_msg]);

                        $int_msg = "The scholarship program '{$info['Name']}' has reached its maximum quota ({$approved_count}/{$info['NumberOfSlots']} slots) and was auto-deactivated.";
                        $internal_admins = $pdo->query("SELECT UserID FROM users WHERE Role = 'Internal_Admin'")->fetchAll(PDO::FETCH_COLUMN);
                        foreach($internal_admins as $admin_id) { 
                            $notif->execute([$admin_id, $int_msg]); 
                        }
                    }
                }
            }

            $told = ($emailed ?? null) === true ? 'by email and in the portal' : (($emailed ?? null) === false ? 'in the portal (the email could not be sent: check the email settings)' : 'in the portal');
            if($status === 'Approved') {
                $_SESSION['success'] = "Application officially Approved! The student is now a Scholar and has been notified $told.";
            } else {
                $_SESSION['success'] = "Application has been $status. The student was notified of the appeal deadline ($appeal_deadline).";
            }
        } catch (PDOException $e) {
            $_SESSION['error'] = "Database Error: " . $e->getMessage();
        }
    }
    $decision_pages = ['Internal_Admin' => '../internal_admin/shortlist.php', 'External_Admin' => '../external_admin/manage_applications.php', 'Super_Admin' => '../super_admin/manage_applications.php'];
    header("Location: " . safeRedirectUrl($_SERVER['HTTP_REFERER'] ?? '', $decision_pages[$_SESSION['role']]));
    exit();
}
